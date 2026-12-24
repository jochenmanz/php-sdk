<?php

declare(strict_types=1);


namespace Dapr\Tests\HostLoops;

use Dapr\Actors\Actor;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Client\Internal\CurlCalls;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use GuzzleHttp\Psr7\ServerRequest;

const LIMIT = 0.8; // seconds for 5 concurrent 0.3 s calls

const LATENCY = 0.3;

function makeClient(string $base, ?ReentrancyTokenContext $tokens = null): DaprClient
{
    putenv('DAPR_HTTP_ENDPOINT=' . $base);

    return DaprClient::over(
        new CurlTransport(SidecarConfig::fromEnvironment()),
        reentrancy: $tokens ?? new ReentrancyTokenContext(),
    );
}

final class HostedCartState
{
    /** @var list<string> */
    public array $items = [];
    public ?string $owner = null;
    public ?string $note = null;
}

#[ActorInterface]
interface HostedCartApi
{
    public function add(string $item): int;
}

final class HostedCart extends Actor implements HostedCartApi
{
    #[\Override]
    public function add(string $item): int
    {
        $this->state(HostedCartState::class)->items[] = $item;

        return count($this->state(HostedCartState::class)->items);
    }
}

/**
 * Two actors load their three properties and save, all in two latencies.
 *
 * @return array{ok: bool, wall: float, leaked: int, second_calls: list<string>}
 */
function runActorStateProbe(DaprClient $client): array
{
    $app = new DaprAppBuilder()->actors(['Cart' => HostedCart::class])->daprClient($client)->build();
    $both = static fn(string $item): array => Concurrent::all(...array_map(
        static fn(string $id): \Closure => static fn(): string => (string) $app->handle(
            new ServerRequest('PUT', "/actors/Cart/{$id}/method/add", body: (string) json_encode($item)),
        )->getBody(),
        ['a', 'b'],
    ));

    $start = microtime(true);
    $both('first');
    $wall = round(microtime(true) - $start, 3);
    $second = $both('second');
    $leaked = leakedCount();

    return [
        'ok' => $wall < 2 * LATENCY + 0.3 && $second === ['2', '2'] && $leaked === 0,
        'wall' => $wall,
        'leaked' => $leaked,
        'second_calls' => $second,
    ];
}

function openCurlHandles(): int
{
    $open = 0;
    foreach (new \ReflectionProperty(Scheduler::class, 'tickers')->getValue(Scheduler::get()) as $ticker => $_) {
        if ($ticker instanceof CurlCalls) {
            $loop = new \ReflectionProperty($ticker, 'curl')->getValue($ticker);
            $open += count(new \ReflectionProperty($loop, 'listeners')->getValue($loop));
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
    $client = DaprClient::create(new SidecarConfig("http://localhost:{$port}"));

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
