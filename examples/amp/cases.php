<?php

declare(strict_types=1);

/**
 * One case per process: `php cases.php <case> <fixture base uri>`. Prints a single `RESULT {json}` line.
 * run.php starts the shared fixture and runs every case; `cases.php --list` names them.
 *
 * The only host-specific code is `AmpHost`, which suspends a top-level `Concurrent::all()` on a Revolt suspension
 * and drives `Scheduler::get()->pump()` from a 5 ms Revolt timer.
 */

namespace Dapr\Examples\Amp\Cases;

use Amp\Future;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\delay;
use function Dapr\Examples\Concurrency\baselineCase;
use function Dapr\Examples\Concurrency\leakedCount;
use function Dapr\Examples\Concurrency\makeClient;
use function Dapr\Examples\Concurrency\runCancellationProbe;

use const Dapr\Examples\Concurrency\LATENCY;
use const Dapr\Examples\Concurrency\LIMIT;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/vendor/autoload.php';
require dirname(__DIR__) . '/concurrency/common.php';

/**
 * Drives the SDK's production {@see Scheduler::pump()} from a Revolt timer only while tasks are pending.
 */
final class AmpHost
{
    private ?string $ticker = null;
    public int $ticks = 0;

    public function __construct(
        private readonly float $period = 0.005,
    ) {}

    public function install(): void
    {
        Scheduler::get()->setWaiter(function (\Closure $whenSettled): void {
            if (\Fiber::getCurrent() === null) {
                return;
            }
            $settled = false;
            $suspension = EventLoop::getSuspension();
            $whenSettled(static function () use (&$settled, $suspension): void {
                $settled = true;
                $suspension->resume();
            });
            $this->ensureTicker();
            if (!$settled) {
                $suspension->suspend();
            }
        });
    }

    public function stop(): void
    {
        Scheduler::get()->setWaiter(null);
        if ($this->ticker !== null) {
            EventLoop::cancel($this->ticker);
            $this->ticker = null;
        }
    }

    public function tickerRunning(): bool
    {
        return $this->ticker !== null;
    }

    private function ensureTicker(): void
    {
        if ($this->ticker !== null) {
            return;
        }
        $this->ticker = EventLoop::repeat($this->period, function (): void {
            $this->ticks++;
            $scheduler = Scheduler::get();
            $scheduler->pump();
            if ($scheduler->liveTasks() === 0 && $scheduler->inFlight() === 0 && $this->ticker !== null) {
                EventLoop::cancel($this->ticker);
                $this->ticker = null;
            }
        });
    }
}

/** A 10 ms Revolt timer that records beat gaps including the trailing interval to stop(). */
final class Heartbeat
{
    /** @var list<float> */
    public array $gaps = [];
    private string $id;
    private float $last;
    private bool $stopped = false;
    private float $trailingGap = 0.0;

    public function __construct()
    {
        $this->last = microtime(true);
        $this->id = EventLoop::repeat(0.01, function (): void {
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
        EventLoop::cancel($this->id);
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
        'mix-amp-delay-and-sdk' => ['gate' => true, 'fn' => mixAmpDelayAndSdk(...)],
        'cancel-in-host-loop' => ['gate' => true, 'fn' => cancelInHostLoop(...)],
        'tokens-context' => ['gate' => true, 'fn' => tokensContext(...)],
        'blocking-stalls-loop' => ['gate' => false, 'fn' => blockingStallsLoop(...)],
    ];
}

function inLoop(\Closure $main): mixed
{
    return async($main)->await();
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

function timerDriven(string $base): array
{
    return inLoop(static fn(): array => withHeartbeat(static function (Heartbeat $beat) use ($base): array {
        $client = makeClient($base, selectTimeout: 0.0);
        $host = new AmpHost(period: 0.005);
        $host->install();
        try {
            $start = microtime(true);
            $keys = Concurrent::all(...array_map(
                static fn(int $i): \Closure => static fn(): string => $client->state->get('s', "k$i")->key,
                range(1, 5),
            ));
            $wall = round(microtime(true) - $start, 3);
            $tickerLeft = $host->tickerRunning();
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
                    && !$tickerLeft
                    && count($beat->gaps) >= 5
                    && $beat->maxGap() < 0.15,
            'wall' => $wall,
            'leaked' => $leaked,
            'ticks' => $host->ticks,
            'ticker_left_running' => $tickerLeft,
        ] + $beat->report();
    }));
}

function concurrentAsyncGroups(string $base): array
{
    return inLoop(static fn(): array => withHeartbeat(static function (Heartbeat $beat) use ($base): array {
        $client = makeClient($base, selectTimeout: 0.0);
        $host = new AmpHost(period: 0.005);
        $host->install();
        try {
            $start = microtime(true);
            $groups = Future\await(array_map(
                static fn(int $g): Future => async(static fn(): array => Concurrent::all(...array_map(
                    static fn(int $i): \Closure => static fn(): string => $client->state->get('s', "g{$g}k{$i}")->key,
                    range(1, 5),
                ))),
                [1, 2, 3],
            ));
            $wall = round(microtime(true) - $start, 3);
            $tickerLeft = $host->tickerRunning();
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
                    && !$tickerLeft
                    && count($beat->gaps) >= 5
                    && $beat->maxGap() < 0.15,
            'wall' => $wall,
            'leaked' => $leaked,
            'calls' => 15,
            'ticks' => $host->ticks,
            'ticker_left_running' => $tickerLeft,
        ] + $beat->report();
    }));
}

function mixAmpDelayAndSdk(string $base): array
{
    return inLoop(static fn(): array => withHeartbeat(static function (Heartbeat $beat) use ($base): array {
        $client = makeClient($base, selectTimeout: 0.0);
        $host = new AmpHost(period: 0.005);
        $host->install();
        try {
            $start = microtime(true);
            [$errors, $values] = Future\awaitAll([
                async(static fn(): array => Concurrent::all(
                    static fn(): string => $client->state->get('s', 'a')->key,
                    static fn(): string => $client->state->get('s', 'b')->key,
                    static fn(): string => $client->state->get('s', 'c')->key,
                )),
                async(static function (): string {
                    delay(LATENCY);

                    return 'delayed';
                }),
            ]);
            $wall = round(microtime(true) - $start, 3);
            $tickerLeft = $host->tickerRunning();
        } finally {
            $host->stop();
            $beat->stop();
        }
        $leaked = leakedCount();

        return [
            'ok' =>
                $wall < LIMIT
                    && $errors === []
                    && ($values[0] ?? null) === ['a', 'b', 'c']
                    && ($values[1] ?? null) === 'delayed'
                    && $leaked === 0
                    && !$tickerLeft
                    && count($beat->gaps) >= 5
                    && $beat->maxGap() < 0.15,
            'wall' => $wall,
            'leaked' => $leaked,
            'ticks' => $host->ticks,
            'ticker_left_running' => $tickerLeft,
        ] + $beat->report();
    }));
}

function cancelInHostLoop(string $base): array
{
    return inLoop(static fn(): array => withHeartbeat(static function (Heartbeat $beat) use ($base): array {
        $client = makeClient($base, selectTimeout: 0.0);
        $host = new AmpHost(period: 0.005);
        $host->install();
        try {
            $probe = runCancellationProbe($client);
            $tickerLeft = $host->tickerRunning();
        } finally {
            $host->stop();
            $beat->stop();
        }

        return (
            [
                'ok' => $probe['ok'] && !$tickerLeft,
                'ticker_left_running' => $tickerLeft,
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
        $client = makeClient($base, selectTimeout: 0.0, tokens: $tokens);
        $host = new AmpHost(period: 0.005);
        $host->install();
        try {
            $sdkInherited = null;
            $parentAfter = null;
            async(static function () use ($tokens, &$sdkInherited, &$parentAfter): void {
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
            })->await();

            $withoutCapture = null;
            $withCapture = null;
            $nestedAfterCapture = null;
            $restoredAfterRun = null;
            async(static function () use (
                $tokens,
                &$withoutCapture,
                &$withCapture,
                &$nestedAfterCapture,
                &$restoredAfterRun,
            ): void {
                $tokens->setToken(['REQ-42']);
                $context = Concurrent::capture();

                $withoutCapture = async(static fn(): array => $tokens->getToken())->await();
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
                })->await();
            })->await();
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
        $client = makeClient($base, selectTimeout: 0.02);
        $start = microtime(true);
        try {
            // Outside Concurrent::all(), $client->state->get() waits blockingly and stalls the Revolt loop.
            Future\await(array_map(
                static fn(int $i): Future => async(static fn(): string => $client->state->get('s', "k$i")->key),
                range(1, 5),
            ));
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
    Scheduler::get()->setWaiter(null);
}
echo 'RESULT ', json_encode($result === [] ? ['ok' => false] : $result), "\n";
// a case must not leave a timer behind: the Revolt loop would keep the process alive at shutdown
foreach (EventLoop::getIdentifiers() as $id) {
    EventLoop::cancel($id);
}
exit(0);
