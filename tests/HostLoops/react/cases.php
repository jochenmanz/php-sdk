<?php

declare(strict_types=1);


namespace Dapr\Tests\HostLoops\React;

use Dapr\Bridge\React\HostLoop;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\HostDriver;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function Dapr\Tests\HostLoops\baselineCase;
use function Dapr\Tests\HostLoops\leakedCount;
use function Dapr\Tests\HostLoops\makeClient;
use function Dapr\Tests\HostLoops\runActorStateProbe;
use function Dapr\Tests\HostLoops\runCancellationProbe;
use function React\Async\async;
use function React\Async\await;
use function React\Promise\all as reactAll;

use const Dapr\Tests\HostLoops\LATENCY;
use const Dapr\Tests\HostLoops\LIMIT;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__) . '/common/common.php';

final class Heartbeat
{
    /** @var list<float> */
    public array $gaps = [];
    private TimerInterface $timer;
    private float $last;
    private bool $stopped = false;
    private float $trailingGap = 0.0;

    public function __construct()
    {
        $this->last = microtime(true);
        $this->timer = Loop::addPeriodicTimer(0.01, function (): void {
            $now = microtime(true);
            $this->gaps[] = $now - $this->last;
            $this->last = $now;
        });
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->trailingGap = microtime(true) - $this->last;
        Loop::cancelTimer($this->timer);
    }

    public function maxGap(): float
    {
        $trailing = $this->stopped ? $this->trailingGap : microtime(true) - $this->last;
        $all = $this->gaps;
        $all[] = $trailing;

        return round(max($all), 3);
    }

    /** @return array<string, mixed> */
    public function report(): array
    {
        return ['heartbeat_max_gap' => $this->maxGap(), 'heartbeats' => count($this->gaps)];
    }
}

/** @return array<string, array{gate: bool, fn: callable(string): array<string, mixed>}> */
function cases(): array
{
    return [
        'baseline' => ['gate' => true, 'fn' => baselineCase(...)],
        'timer-driven' => ['gate' => true, 'fn' => timerDriven(...)],
        'concurrent-async-groups' => ['gate' => true, 'fn' => concurrentAsyncGroups(...)],
        'mix-react-timer-and-sdk' => ['gate' => true, 'fn' => mixReactTimerAndSdk(...)],
        'cancel-in-host-loop' => ['gate' => true, 'fn' => static fn(string $base): array => probeInHostLoop($base, runCancellationProbe(...))],
        'actor-state' => ['gate' => true, 'fn' => static fn(string $base): array => probeInHostLoop($base, runActorStateProbe(...))],
        'tokens-context' => ['gate' => true, 'fn' => tokensContext(...)],
        'blocking-stalls-loop' => ['gate' => false, 'fn' => blockingStallsLoop(...)],
    ];
}

function inLoop(\Closure $main): mixed
{
    $result = null;
    $failure = null;
    async($main)()->then(static function (mixed $value) use (&$result): void {
        $result = $value;
    }, static function (\Throwable $e) use (&$failure): void {
        $failure = $e;
    });
    Loop::run();
    if ($failure !== null) {
        throw $failure;
    }

    return $result;
}

/** @param \Closure(Heartbeat): array<string, mixed> $body */
function withHeartbeat(\Closure $body): array
{
    $beat = new Heartbeat();
    try {
        return $body($beat);
    } finally {
        $beat->stop();
    }
}

/** @return PromiseInterface<string> */
function reactDelay(float $seconds, string $value): PromiseInterface
{
    $deferred = new Deferred();
    Loop::addTimer($seconds, static fn() => $deferred->resolve($value));

    return $deferred->promise();
}

function timerDriven(string $base): array
{
    return inLoop(static fn(): array => withHeartbeat(static function (Heartbeat $beat) use ($base): array {
        $client = makeClient($base);
        $host = new HostLoop(period: 0.005);
        $host->install();
        try {
            $start = microtime(true);
            $keys = Concurrent::all(...array_map(
                static fn(int $i): \Closure => static fn(): string => $client->state->get('s', "k$i")->key,
                range(1, 5),
            ));
            $wall = round(microtime(true) - $start, 3);
            $timerLeft = $host->running();
        } finally {
            $host->stop();
            $beat->stop();
        }
        $leaked = leakedCount();

        return [
            'ok' =>
                $wall < LIMIT
                    && $keys === ['k1', 'k2', 'k3', 'k4', 'k5']
                    && $leaked === 0
                    && !$timerLeft
                    && count($beat->gaps) >= 5
                    && $beat->maxGap() < 0.15,
            'wall' => $wall,
            'leaked' => $leaked,
            'ticks' => $host->ticks,
            'timer_left_running' => $timerLeft,
        ] + $beat->report();
    }));
}

function concurrentAsyncGroups(string $base): array
{
    return inLoop(static fn(): array => withHeartbeat(static function (Heartbeat $beat) use ($base): array {
        $client = makeClient($base);
        $host = new HostLoop(period: 0.005);
        $host->install();
        try {
            $start = microtime(true);
            $groups = await(reactAll(array_map(
                static fn(int $g): PromiseInterface => async(static fn(): array => Concurrent::all(...array_map(
                    static fn(int $i): \Closure => static fn(): string => $client->state->get('s', "g{$g}k{$i}")->key,
                    range(1, 5),
                )))(),
                [1, 2, 3],
            )));
            $wall = round(microtime(true) - $start, 3);
            $timerLeft = $host->running();
        } finally {
            $host->stop();
            $beat->stop();
        }
        $leaked = leakedCount();
        $expected = [
            ['g1k1', 'g1k2', 'g1k3', 'g1k4', 'g1k5'],
            ['g2k1', 'g2k2', 'g2k3', 'g2k4', 'g2k5'],
            ['g3k1', 'g3k2', 'g3k3', 'g3k4', 'g3k5'],
        ];

        return [
            'ok' =>
                $wall < LIMIT
                    && $groups === $expected
                    && $leaked === 0
                    && !$timerLeft
                    && count($beat->gaps) >= 5
                    && $beat->maxGap() < 0.15,
            'wall' => $wall,
            'leaked' => $leaked,
            'calls' => 15,
            'ticks' => $host->ticks,
            'timer_left_running' => $timerLeft,
        ] + $beat->report();
    }));
}

function mixReactTimerAndSdk(string $base): array
{
    return inLoop(static fn(): array => withHeartbeat(static function (Heartbeat $beat) use ($base): array {
        $client = makeClient($base);
        $host = new HostLoop(period: 0.005);
        $host->install();
        try {
            $start = microtime(true);
            $values = await(reactAll([
                async(static fn(): array => Concurrent::all(
                    static fn(): string => $client->state->get('s', 'a')->key,
                    static fn(): string => $client->state->get('s', 'b')->key,
                    static fn(): string => $client->state->get('s', 'c')->key,
                ))(),
                reactDelay(LATENCY, 'delayed'),
            ]));
            $wall = round(microtime(true) - $start, 3);
            $timerLeft = $host->running();
        } finally {
            $host->stop();
            $beat->stop();
        }
        $leaked = leakedCount();

        return [
            'ok' =>
                $wall < LIMIT
                    && ($values[0] ?? null) === ['a', 'b', 'c']
                    && ($values[1] ?? null) === 'delayed'
                    && $leaked === 0
                    && !$timerLeft
                    && count($beat->gaps) >= 5
                    && $beat->maxGap() < 0.15,
            'wall' => $wall,
            'leaked' => $leaked,
            'ticks' => $host->ticks,
            'timer_left_running' => $timerLeft,
        ] + $beat->report();
    }));
}

/** @param \Closure(\Dapr\Client\DaprClient): array<string, mixed> $run */
function probeInHostLoop(string $base, \Closure $run): array
{
    return inLoop(static fn(): array => withHeartbeat(static function (Heartbeat $beat) use ($base, $run): array {
        $client = makeClient($base);
        $host = new HostLoop(period: 0.005);
        $host->install();
        try {
            $probe = $run($client);
            $timerLeft = $host->running();
        } finally {
            $host->stop();
            $beat->stop();
        }

        return (
            [
                'ok' => $probe['ok'] && $beat->maxGap() < (LATENCY * 0.8) && !$timerLeft,
                'timer_left_running' => $timerLeft,
            ]
            + $probe
            + $beat->report()
        );
    }));
}

function tokensContext(string $base): array
{
    return inLoop(static function () use ($base): array {
        $tokens = new ReentrancyTokenContext();
        $client = makeClient($base, tokens: $tokens);
        $host = new HostLoop(period: 0.005);
        $host->install();
        try {
            $tokens->setToken(['PARENT']);
            $sdkInherited = Concurrent::all(
                static fn(): array => $tokens->getToken(),
                static function () use ($tokens): array {
                    $tokens->setToken(['CHILD']);

                    return $tokens->getToken();
                },
                static fn(): array => Concurrent::all(static fn(): array => $tokens->getToken()),
            );
            $parentAfter = $tokens->getToken();

            $tokens->setToken(['REQ-42']);
            $context = new \Dapr\Concurrency\Internal\Context();

            $withoutCapture = await(async(static fn(): array => $tokens->getToken())());
            $withCapture = null;
            $nestedAfterCapture = null;
            $restoredAfterRun = null;
            await(
                async(static function () use (
                    $tokens,
                    $context,
                    &$withCapture,
                    &$nestedAfterCapture,
                    &$restoredAfterRun,
                ): void {
                    $tokens->setToken(['PRE-EXISTING']);
                    $context->run(static function () use ($tokens, &$withCapture, &$nestedAfterCapture): void {
                        $withCapture = $tokens->getToken();
                        $nestedAfterCapture = Concurrent::all(static fn(): array => $tokens->getToken());
                    });
                    $restoredAfterRun = $tokens->getToken();
                })(),
            );
        } finally {
            $host->stop();
        }

        unset($client);

        return [
            'ok' =>
                $sdkInherited === [['PARENT'], ['CHILD'], [['PARENT']]]
                    && $parentAfter === ['PARENT']
                    && $withoutCapture === []
                    && $withCapture === ['REQ-42']
                    && $nestedAfterCapture === [['REQ-42']]
                    && $restoredAfterRun === ['PRE-EXISTING'],
            'leaked' => leakedCount(),
            'sdk_inherited' => $sdkInherited,
            'without_capture' => $withoutCapture,
            'with_capture' => $withCapture,
            'nested_after_capture' => $nestedAfterCapture,
            'restored_after_run' => $restoredAfterRun,
        ];
    });
}

function blockingStallsLoop(string $base): array
{
    return inLoop(static fn(): array => withHeartbeat(static function (Heartbeat $beat) use ($base): array {
        $client = makeClient($base);
        $start = microtime(true);
        try {
            // Outside Concurrent::all(), $client->state->get() blocks and stalls the React event loop.
            await(reactAll(array_map(
                static fn(int $i): PromiseInterface => async(static fn(): string => $client->state->get(
                    's',
                    "k$i",
                )->key)(),
                range(1, 5),
            )));
        } finally {
            $beat->stop();
        }
        $wall = round(microtime(true) - $start, 3);
        $leaked = leakedCount();
        $stalled = $beat->maxGap() > (LATENCY * 0.8);

        return [
            'ok' => $stalled && $leaked === 0,
            'wall' => $wall,
            'leaked' => $leaked,
            'blocked_whole_loop' => $stalled,
        ] + $beat->report();
    }));
}

if (($argv[1] ?? '') === '--list') {
    foreach (cases() as $name => $case) {
        echo $name, "\t", $case['gate'] ? 'gate' : 'info', "\n";
    }

    return;
}
$name = $argv[1] ?? '';
$all = cases();
if (!isset($all[$name])) {
    fwrite(STDERR, "unknown case '$name'\n");
    exit(2);
}
try {
    $result = $all[$name]['fn']($argv[2] ?? 'http://127.0.0.1:8080');
} catch (\Throwable $e) {
    $result = ['ok' => false, 'error' => $e::class . ': ' . $e->getMessage()];
} finally {
    HostDriver::setWaiter(null);
    Loop::stop();
}
echo 'RESULT ', json_encode($result === [] ? ['ok' => false] : $result), "\n";
exit(0);
