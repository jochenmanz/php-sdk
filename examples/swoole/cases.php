<?php

declare(strict_types=1);

/**
 * One case per process: `php cases.php <case> <fixture base uri>`. Prints a single `RESULT {json}` line.
 * run.php starts the shared fixture and runs every case; `cases.php --list` names them.
 *
 * The only host-specific code is `SwooleHost`, which suspends a top-level `Concurrent::all()` on a
 * `Swoole\Coroutine\Channel` and drives `Scheduler::get()->pump()` from a 5 ms `Swoole\Timer::tick()`.
 * Both Swoole curl hook bits (`SWOOLE_HOOK_CURL | SWOOLE_HOOK_NATIVE_CURL`) must stay off because hooked curl
 * breaks Guzzle 8.
 */

namespace Dapr\Examples\Swoole\Cases;

use Dapr\Client\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use GuzzleHttp\Exception\InvalidArgumentException as GuzzleInvalidArgumentException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;
use Swoole\Runtime;
use Swoole\Timer;

use function Dapr\Examples\Concurrency\baselineCase;
use function Dapr\Examples\Concurrency\leakedCount;
use function Dapr\Examples\Concurrency\makeClient;
use function Dapr\Examples\Concurrency\runCancellationProbe;

use const Dapr\Examples\Concurrency\LATENCY;
use const Dapr\Examples\Concurrency\LIMIT;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/concurrency/common.php';

/** Both Swoole curl hook bits (SWOOLE_HOOK_NATIVE_CURL is a separate bit included in SWOOLE_HOOK_ALL when built). */
function curlHookMask(): int
{
    return \SWOOLE_HOOK_CURL | (defined('SWOOLE_HOOK_NATIVE_CURL') ? \SWOOLE_HOOK_NATIVE_CURL : 0);
}

function noCurlFlags(): int
{
    return \SWOOLE_HOOK_ALL & ~curlHookMask();
}

/**
 * Drives the SDK's production {@see Scheduler::pump()} from a Swoole timer only while tasks are pending.
 */
final class SwooleHost
{
    private ?int $timer = null;
    public int $ticks = 0;
    /** @var list<Channel> */
    private array $ready = [];

    public function __construct(
        private readonly int $periodMs = 5,
    ) {}

    public function install(): void
    {
        Scheduler::get()->setWaiter(function (\Closure $whenSettled): void {
            if (Coroutine::getCid() < 0) {
                return;
            }
            $channel = new Channel(1);
            $whenSettled(function () use ($channel): void {
                $this->ready[] = $channel;
            });
            $this->ensureTimer();
            $channel->pop();
        });
    }

    public function stop(): void
    {
        Scheduler::get()->setWaiter(null);
        if ($this->timer !== null) {
            Timer::clear($this->timer);
            $this->timer = null;
        }
        $this->ready = [];
    }

    public function timerRunning(): bool
    {
        return $this->timer !== null;
    }

    private function ensureTimer(): void
    {
        if ($this->timer !== null) {
            return;
        }
        $this->timer = Timer::tick($this->periodMs, function (): void {
            $this->ticks++;
            $scheduler = Scheduler::get();
            $scheduler->pump();
            if ($scheduler->liveTasks() === 0 && $scheduler->inFlight() === 0 && $this->timer !== null) {
                Timer::clear($this->timer);
                $this->timer = null;
            }
            while ($this->ready !== []) {
                $channel = array_shift($this->ready);
                $channel->push(true);
            }
        });
    }
}

/** A 10 ms Swoole coroutine heartbeat that records beat gaps including the trailing interval to stop(). */
final class Heartbeat
{
    /** @var list<float> */
    public array $gaps = [];
    private float $last;
    private bool $stopped = false;
    private float $trailingGap = 0.0;

    public function __construct()
    {
        $this->last = microtime(true);
        spawn(function (): void {
            while (!$this->stopped) {
                Coroutine::sleep(0.01);
                if ($this->stopped) {
                    break;
                }
                $now = microtime(true);
                $this->gaps[] = $now - $this->last;
                $this->last = $now;
            }
        });
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->trailingGap = microtime(true) - $this->last;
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
        'concurrent-coroutines' => ['gate' => true, 'fn' => concurrentCoroutines(...)],
        'cancel-in-host-loop' => ['gate' => true, 'fn' => cancelInHostLoop(...)],
        'tokens-context' => ['gate' => true, 'fn' => tokensContext(...)],
        'blocking-stalls-loop' => ['gate' => false, 'fn' => blockingStallsLoop(...)],
        'curl-hook-breaks-guzzle' => ['gate' => true, 'fn' => curlHookBreaksGuzzle(...)],
    ];
}

/** @return list<string> failures of coroutines and of the main coroutine, so a crash becomes a result instead */
function failures(?string $add = null): array
{
    static $failures = [];
    if ($add !== null) {
        $failures[] = $add;
    }

    return $failures;
}

function spawn(\Closure $fn): void
{
    Coroutine::create(static function () use ($fn): void {
        try {
            $fn();
        } catch (\Throwable $e) {
            failures($e::class . ': ' . $e->getMessage());
        }
    });
}

/** Runs $main in Swoole\Coroutine\run with exactly the given hook flags (Co\run would otherwise enable all hooks). */
function runCoroutine(int $hooks, \Closure $main): void
{
    Coroutine::set(['hook_flags' => $hooks]);
    \Swoole\Coroutine\run(static function () use ($main): void {
        try {
            $main();
        } catch (\Throwable $e) {
            failures($e::class . ': ' . $e->getMessage());
        }
    });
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
    $out = [];
    runCoroutine(noCurlFlags(), static function () use ($base, &$out): void {
        $out = withHeartbeat(static function (Heartbeat $beat) use ($base): array {
            $curlHooked = (Runtime::getHookFlags() & curlHookMask()) !== 0;
            $client = makeClient($base, selectTimeout: 0.0);
            $host = new SwooleHost(periodMs: 5);
            $host->install();
            try {
                $start = microtime(true);
                $keys = Concurrent::all(...array_map(
                    static fn(int $i): \Closure => static fn(): string => $client->state->get('s', "k$i")->key,
                    range(1, 5),
                ));
                $wall = round(microtime(true) - $start, 3);
                $timerLeft = $host->timerRunning();
            } finally {
                $host->stop();
                $beat->stop();
            }
            $leaked = leakedCount();

            return [
                'ok' =>
                    !$curlHooked
                        && $wall < LIMIT
                        && $keys === ['k1', 'k2', 'k3', 'k4', 'k5']
                        && $leaked === 0
                        && !$timerLeft
                        && count($beat->gaps) >= 5
                        && $beat->maxGap() < 0.15,
                'wall' => $wall,
                'leaked' => $leaked,
                'curl_hooked' => $curlHooked,
                'ticks' => $host->ticks,
                'timer_left_running' => $timerLeft,
            ] + $beat->report();
        });
    });

    return $out;
}

function concurrentCoroutines(string $base): array
{
    $out = [];
    runCoroutine(noCurlFlags(), static function () use ($base, &$out): void {
        $out = withHeartbeat(static function (Heartbeat $beat) use ($base): array {
            $curlHooked = (Runtime::getHookFlags() & curlHookMask()) !== 0;
            $client = makeClient($base, selectTimeout: 0.0);
            $host = new SwooleHost(periodMs: 5);
            $host->install();
            $groups = [];
            try {
                $start = microtime(true);
                $wg = new WaitGroup();
                foreach ([1, 2, 3] as $g) {
                    $wg->add();
                    spawn(static function () use ($client, $g, &$groups, $wg): void {
                        try {
                            $groups[$g] = Concurrent::all(...array_map(
                                static fn(int $i): \Closure => static fn(): string => $client->state->get(
                                    's',
                                    "g{$g}k{$i}",
                                )->key,
                                range(1, 5),
                            ));
                        } finally {
                            $wg->done();
                        }
                    });
                }
                $wg->wait();
                $wall = round(microtime(true) - $start, 3);
                $timerLeft = $host->timerRunning();
            } finally {
                $host->stop();
                $beat->stop();
            }
            ksort($groups);
            $leaked = leakedCount();
            $expected = [
                1 => ['g1k1', 'g1k2', 'g1k3', 'g1k4', 'g1k5'],
                2 => ['g2k1', 'g2k2', 'g2k3', 'g2k4', 'g2k5'],
                3 => ['g3k1', 'g3k2', 'g3k3', 'g3k4', 'g3k5'],
            ];

            return [
                'ok' =>
                    !$curlHooked
                        && $wall < LIMIT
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
        });
    });

    return $out;
}

function cancelInHostLoop(string $base): array
{
    $out = [];
    runCoroutine(noCurlFlags(), static function () use ($base, &$out): void {
        $out = withHeartbeat(static function (Heartbeat $beat) use ($base): array {
            $client = makeClient($base, selectTimeout: 0.0);
            $host = new SwooleHost(periodMs: 5);
            $host->install();
            try {
                $probe = runCancellationProbe($client);
                $timerLeft = $host->timerRunning();
            } finally {
                $host->stop();
                $beat->stop();
            }

            return (
                [
                    'ok' => $probe['ok'] && !$timerLeft,
                    'timer_left_running' => $timerLeft,
                ]
                + $probe
                + $beat->report()
            );
        });
    });

    return $out;
}

function tokensContext(string $base): array
{
    $out = [];
    runCoroutine(noCurlFlags(), static function () use ($base, &$out): void {
        $tokens = new ReentrancyTokenContext();
        $client = makeClient($base, selectTimeout: 0.0, tokens: $tokens);
        $host = new SwooleHost(periodMs: 5);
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

            $capturedInGo = [];
            $nestedInGo = [];
            $restoredInGo = [];
            $wg = new WaitGroup();
            foreach (['REQ-A' => 0.0, 'REQ-B' => 0.01] as $req => $delay) {
                $sourceFiber = new \Fiber(static function () use ($tokens, $req): \Dapr\Concurrency\Context {
                    $tokens->setToken([$req]);

                    return Concurrent::capture();
                });
                $sourceFiber->start();
                $context = $sourceFiber->getReturn();
                $wg->add();
                spawn(static function () use (
                    $tokens,
                    $context,
                    $req,
                    $delay,
                    &$capturedInGo,
                    &$nestedInGo,
                    &$restoredInGo,
                    $wg,
                ): void {
                    try {
                        Coroutine::sleep($delay);
                        $workerFiber = new \Fiber(static function () use (
                            $tokens,
                            $context,
                            $req,
                            &$capturedInGo,
                            &$nestedInGo,
                            &$restoredInGo,
                        ): void {
                            $tokens->setToken(['PRE-' . $req]);
                            $context->run(static function () use ($tokens, $req, &$capturedInGo, &$nestedInGo): void {
                                $capturedInGo[$req] = $tokens->getToken();
                                $nestedInGo[$req] = Concurrent::all(static fn(): array => $tokens->getToken());
                            });
                            $restoredInGo[$req] = $tokens->getToken();
                        });
                        $workerFiber->start();
                    } finally {
                        $wg->done();
                    }
                });
            }
            $wg->wait();

            $bareCoroutines = [];
            foreach (['A' => 0.0, 'B' => 0.01] as $name => $delay) {
                $wg->add();
                spawn(static function () use ($tokens, $name, $delay, &$bareCoroutines, $wg): void {
                    try {
                        Coroutine::sleep($delay);
                        $tokens->setToken([$name]);
                        Coroutine::sleep(0.05);
                        $bareCoroutines[$name] = $tokens->getToken();
                    } finally {
                        $wg->done();
                    }
                });
            }
            $wg->wait();
        } finally {
            $host->stop();
        }

        unset($client);
        ksort($capturedInGo);
        ksort($nestedInGo);
        ksort($restoredInGo);
        ksort($bareCoroutines);

        $out = [
            'ok' =>
                $sdkInherited === [['PARENT'], ['CHILD'], [['PARENT']]]
                    && $parentAfter === ['PARENT']
                    && $capturedInGo === ['REQ-A' => ['REQ-A'], 'REQ-B' => ['REQ-B']]
                    && $nestedInGo === ['REQ-A' => [['REQ-A']], 'REQ-B' => [['REQ-B']]]
                    && $restoredInGo === ['REQ-A' => ['PRE-REQ-A'], 'REQ-B' => ['PRE-REQ-B']],
            'leaked' => leakedCount(),
            'sdk_inherited' => $sdkInherited,
            'captured_in_go' => $capturedInGo,
            'nested_in_go' => $nestedInGo,
            'restored_in_go' => $restoredInGo,
            'bare_coroutines_share_main_token' => $bareCoroutines,
        ];
    });

    return $out;
}

function blockingStallsLoop(string $base): array
{
    $out = [];
    runCoroutine(noCurlFlags(), static function () use ($base, &$out): void {
        $out = withHeartbeat(static function (Heartbeat $beat) use ($base): array {
            $client = makeClient($base, selectTimeout: 0.02);
            $wg = new WaitGroup();
            $start = microtime(true);
            try {
                // Outside Concurrent::all(), $client->state->get() waits blockingly and stalls the whole Swoole worker.
                foreach (range(1, 5) as $i) {
                    $wg->add();
                    spawn(static function () use ($client, $i, $wg): void {
                        try {
                            $client->state->get('s', "k$i");
                        } finally {
                            $wg->done();
                        }
                    });
                }
                $wg->wait();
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
                'blocked_whole_worker' => $stalled,
            ] + $beat->report();
        });
    });

    return $out;
}

function curlHookBreaksGuzzle(string $base): array
{
    $out = [];
    runCoroutine(curlHookMask(), static function () use ($base, &$out): void {
        $curlHooked = (Runtime::getHookFlags() & curlHookMask()) !== 0;
        $client = makeClient($base, selectTimeout: 0.0);
        $error = null;
        try {
            $client->state->get('s', 'k1');
        } catch (\Throwable $e) {
            $error = $e;
        }
        $leaked = leakedCount();
        $expectedError =
            $error instanceof GuzzleInvalidArgumentException
            && str_contains($error->getMessage(), 'CURLOPT_PROTOCOLS_STR');

        $out = [
            'ok' => $curlHooked && $expectedError && $leaked === 0,
            'leaked' => $leaked,
            'curl_hooked' => $curlHooked,
            'native_curl_constant_defined' => defined('SWOOLE_HOOK_NATIVE_CURL'),
            'hooked_curl_error' => $error === null ? null : $error::class . ': ' . $error->getMessage(),
        ];
    });

    return $out;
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
if (!extension_loaded('swoole') && $name !== 'baseline') {
    echo 'RESULT ', json_encode(['skipped' => 'swoole extension not loaded']), "\n";

    return;
}
try {
    $result = $all[$name]['fn']($argv[2] ?? 'http://127.0.0.1:8080');
} catch (\Throwable $e) {
    $result = ['ok' => false, 'error' => $e::class . ': ' . $e->getMessage()];
} finally {
    Scheduler::get()->setWaiter(null);
    if (extension_loaded('swoole')) {
        Timer::clearAll();
    }
}
if (failures() !== []) {
    $result = ['ok' => false, 'errors' => array_slice(failures(), 0, 3)] + $result;
}
echo 'RESULT ', json_encode($result === [] ? ['ok' => false] : $result), "\n";
exit(0);
