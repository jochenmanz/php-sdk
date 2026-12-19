<?php

declare(strict_types=1);

/**
 * Shared SDK helpers for the Swoole, Amp and ReactPHP host checks: client setup, leak accounting,
 * baseline concurrency/order check, and 3-level nested cancellation workload.
 */

namespace Dapr\Examples\Concurrency;

use Dapr\Client\DaprClient;
use Dapr\Client\DaprHttpClient;
use Dapr\Client\Internal\CurlTicker;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use GuzzleHttp\Handler\CurlMultiHandler;

const LIMIT = 0.8; // seconds for 5 concurrent 0.3 s calls

const LATENCY = 0.3;

function makeClient(string $base, float $selectTimeout = 0.0, ?ReentrancyTokenContext $tokens = null): DaprClient
{
    putenv('DAPR_HTTP_ENDPOINT=' . $base);

    return DaprClient::create(
        httpClient: DaprHttpClient::fromEnvironment(selectTimeout: $selectTimeout),
        reentrancyTokenContext: $tokens,
    );
}

/** Open cURL handles across every CurlTicker attached to the production Scheduler. */
function openCurlHandles(): int
{
    $open = 0;
    $tickers = new \ReflectionProperty(Scheduler::class, 'tickers')->getValue(Scheduler::get());
    foreach ($tickers as $ticker => $_) {
        if (!$ticker instanceof CurlTicker) {
            continue;
        }
        $multi = new \ReflectionProperty($ticker, 'multi')->getValue($ticker);
        if ($multi instanceof CurlMultiHandler) {
            $open += count(new \ReflectionProperty(CurlMultiHandler::class, 'handles')->getValue($multi));
        }
    }

    return $open;
}

function leakedCount(): int
{
    $scheduler = Scheduler::get();

    return max(openCurlHandles(), $scheduler->inFlight(), $scheduler->liveTasks());
}

/** @return array<string, mixed> */
function baselineCase(string $base): array
{
    $port = parse_url($base, PHP_URL_PORT);
    $client = DaprClient::create(httpClient: DaprHttpClient::sidecar($port));

    $start = microtime(true);
    $items = Concurrent::all(...array_map(
        static fn(int $i): \Closure => static fn(): string => $client->state->get('s', "k$i")->key,
        range(1, 5),
    ));
    $wall = round(microtime(true) - $start, 3);

    $ordered = Concurrent::all(
        static fn(): string => $client->state->get('s', 'delay-350-a')->key,
        static fn(): string => $client->state->get('s', 'delay-200-b')->key,
        static fn(): string => $client->state->get('s', 'delay-100-c')->key,
    );

    $nestedStart = microtime(true);
    $nested = Concurrent::all(
        static fn(): array => Concurrent::all(
            static fn(): string => $client->state->get('s', 'n1')->key,
            static fn(): string => $client->state->get('s', 'n2')->key,
        ),
        static fn(): string => $client->state->get('s', 'n3')->key,
    );
    $nestedWall = round(microtime(true) - $nestedStart, 3);

    $leaked = leakedCount();

    return [
        'ok' =>
            $wall < LIMIT
                && $nestedWall < LIMIT
                && $items === ['k1', 'k2', 'k3', 'k4', 'k5']
                && $ordered === ['delay-350-a', 'delay-200-b', 'delay-100-c']
                && $nested === [['n1', 'n2'], 'n3']
                && $leaked === 0,
        'wall' => $wall,
        'leaked' => $leaked,
        'nested_wall' => $nestedWall,
        'order_preserved' => $ordered === ['delay-350-a', 'delay-200-b', 'delay-100-c'],
    ];
}

/**
 * Runs a 3-level nested Concurrent::all() where one sibling fails after 80 ms beside 4 slow (2 s) siblings.
 *
 * @return array{
 *   ok: bool,
 *   wall: float,
 *   leaked: int,
 *   last_finally_after_failure: ?float,
 *   finally_blocks: int,
 *   cancelled_thrown: int,
 *   error: ?string,
 * }
 */
function runCancellationProbe(DaprClient $client): array
{
    $finally = [];
    $cancelled = 0;
    $failedAt = null;
    $mark = static function (string $name) use (&$finally): void {
        $finally[$name] = microtime(true);
    };
    $waitSlow = static function (string $name, string $key) use ($client, $mark, &$cancelled): \Closure {
        return static function () use ($client, $mark, $name, $key, &$cancelled): void {
            try {
                $client->state->get('s', $key);
            } catch (TaskCancelled $e) {
                $cancelled++;
                throw $e;
            } finally {
                $mark($name);
            }
        };
    };

    $start = microtime(true);
    $error = null;
    try {
        Concurrent::all(
            static function () use ($client, &$failedAt): void {
                try {
                    $client->state->get('s', 'fail');
                } catch (\Throwable $e) {
                    $failedAt = microtime(true);
                    throw $e;
                }
            },
            $waitSlow('B', 'slow-b'),
            static function () use ($mark, $waitSlow): void {
                try {
                    Concurrent::all($waitSlow('D1', 'slow-d1'), static fn() => Concurrent::all(
                        $waitSlow('D2a', 'slow-d2a'),
                        $waitSlow('D2b', 'slow-d2b'),
                    ));
                } finally {
                    $mark('C');
                }
            },
        );
    } catch (\Throwable $e) {
        $error = $e::class;
    }

    $wall = round(microtime(true) - $start, 3);
    $after = $failedAt === null || $finally === [] ? null : round(max($finally) - $failedAt, 3);
    $leaked = leakedCount();

    return [
        'ok' =>
            $error === DaprException::class
                && $after !== null
                && $after <= 0.05
                && $wall < 0.3
                && count($finally) === 5
                && $cancelled === 4
                && $leaked === 0,
        'wall' => $wall,
        'leaked' => $leaked,
        'last_finally_after_failure' => $after,
        'finally_blocks' => count($finally),
        'cancelled_thrown' => $cancelled,
        'error' => $error,
    ];
}
