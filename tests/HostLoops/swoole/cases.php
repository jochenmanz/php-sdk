<?php

declare(strict_types=1);


namespace Dapr\Tests\HostLoops\Swoole;

use Dapr\Actors\ActorReference;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Bridge\Swoole\HostLoop;
use Dapr\Client\DaprClient;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\HostDriver;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\Codec;
use Dapr\Worker\Internal\AppTransport;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemSignature;
use Dapr\Workflow\Registry;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Log\NullLogger;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Swoole\Runtime;
use Swoole\Timer;

use function Dapr\Tests\HostLoops\baselineCase;
use function Dapr\Tests\HostLoops\leakedCount;
use function Dapr\Tests\HostLoops\makeClient;
use function Dapr\Tests\HostLoops\runActorStateProbe;
use function Dapr\Tests\HostLoops\runCancellationProbe;

use const Dapr\Tests\HostLoops\LATENCY;
use const Dapr\Tests\HostLoops\LIMIT;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__) . '/common/common.php';

/** Both Swoole curl hook bits (SWOOLE_HOOK_NATIVE_CURL is a separate bit included in SWOOLE_HOOK_ALL when built). */
function curlHookMask(): int
{
    return \SWOOLE_HOOK_CURL | (defined('SWOOLE_HOOK_NATIVE_CURL') ? \SWOOLE_HOOK_NATIVE_CURL : 0);
}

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
        'cancel-in-host-loop' => ['gate' => true, 'fn' => static fn(string $base): array => probeInHostLoop($base, runCancellationProbe(...))],
        'actor-state' => ['gate' => true, 'fn' => static fn(string $base): array => probeInHostLoop($base, runActorStateProbe(...))],
        'tokens-context' => ['gate' => true, 'fn' => tokensContext(...)],
        'app-handler' => ['gate' => true, 'fn' => static fn(string $base): array => probeInHostLoop($base, appHandler(...))],
        'blocking-stalls-loop' => ['gate' => false, 'fn' => blockingStallsLoop(...)],
        'hooks' => ['gate' => true, 'fn' => hooks(...)],
        'endless-workflow' => ['gate' => true, 'fn' => endlessWorkflow(...)],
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

function runCoroutine(\Closure $main): void
{
    Coroutine::set(['hook_flags' => 0]);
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
    runCoroutine(static function () use ($base, &$out): void {
        $out = withHeartbeat(static function (Heartbeat $beat) use ($base): array {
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
        });
    });

    return $out;
}

function concurrentCoroutines(string $base): array
{
    $out = [];
    runCoroutine(static function () use ($base, &$out): void {
        $out = withHeartbeat(static function (Heartbeat $beat) use ($base): array {
            $client = makeClient($base);
            $host = new HostLoop(period: 0.005);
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
                $timerLeft = $host->running();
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
        });
    });

    return $out;
}

/** @param \Closure(\Dapr\Client\DaprClient): array<string, mixed> $run */
function probeInHostLoop(string $base, \Closure $run): array
{
    $out = [];
    runCoroutine(static function () use ($base, $run, &$out): void {
        $out = withHeartbeat(static function (Heartbeat $beat) use ($base, $run): array {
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
        });
    });

    return $out;
}

function tokensContext(string $base): array
{
    $out = [];
    runCoroutine(static function () use ($base, &$out): void {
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

            $capturedInGo = [];
            $nestedInGo = [];
            $restoredInGo = [];
            $wg = new WaitGroup();
            foreach (['REQ-A' => 0.0, 'REQ-B' => 0.01] as $req => $delay) {
                $sourceFiber = new \Fiber(static function () use ($tokens, $req): \Dapr\Concurrency\Internal\Context {
                    $tokens->setToken([$req]);

                    return new \Dapr\Concurrency\Internal\Context();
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

/**
 * One worker serves two requests at the same time, as docs/hosting.md shows. The calls of each go on with its own
 * reentrancy token.
 *
 * @return array<string, mixed>
 */
function appHandler(DaprClient $client): array
{
    $app = new DaprAppBuilder()
        ->daprClient($client)
        ->invocation('work', static function () use ($client): mixed {
            $client->state->get('s', 'k');

            return $client->actor->invoke(new ActorReference('1', 'Cart'), 'owner');
        })
        ->build();

    $answers = [];
    $wg = new WaitGroup();
    $start = microtime(true);
    foreach (['A' => 0.001, 'B' => 0.05] as $token => $delay) {
        $wg->add();
        spawn(static function () use ($app, $token, $delay, &$answers, $wg): void {
            try {
                Coroutine::sleep($delay);
                $request = new ServerRequest('POST', '/work', ['Dapr-Reentrancy-Id' => $token]);
                [$response] = Concurrent::all(static fn() => $app->handle($request));
                $answers[$token] = (string) $response->getBody();
            } finally {
                $wg->done();
            }
        });
    }
    $wg->wait();
    $wall = round(microtime(true) - $start, 3);

    return [
        'ok' => $answers === ['A' => '"A"', 'B' => '"B"'] && $wall < 3 * LATENCY && leakedCount() === 0,
        'wall' => $wall,
        'answers' => $answers,
    ];
}

function blockingStallsLoop(string $base): array
{
    $out = [];
    runCoroutine(static function () use ($base, &$out): void {
        $out = withHeartbeat(static function (Heartbeat $beat) use ($base): array {
            $client = makeClient($base);
            $wg = new WaitGroup();
            $start = microtime(true);
            try {
                // Outside Concurrent::all(), $client->state->get() blocks and stalls the whole Swoole worker.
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

/**
 * Code that a hook turns into a wait of Swoole crashes PHP in a task or a workflow, and so do the cURL hooks in every call. The
 * SDK refuses to go on instead. A call outside of a task works with the other hooks.
 *
 * @return array<string, mixed>
 */
function hooks(string $base): array
{
    $answers = [];
    runCoroutine(static function () use ($base, &$answers): void {
        $client = makeClient($base);
        $call = static fn(): string => $client->state->get('s', 'k1')->key;
        $block = static function (): string {
            usleep(1_000);

            return 'blocked';
        };
        $app = new DaprAppBuilder()->workflows(new Registry()->workflow('Blocks', $block), 'secret')->build();
        $turn = new Codec()->encode('WorkItem', ['workflowRequest' => [
            'instanceId' => 'order-1',
            'newEvents' => [['eventId' => -1, 'executionStarted' => ['name' => 'Blocks']]],
        ]]);
        $request = new ServerRequest('POST', HttpExecutor::PATH, [
            WorkItemSignature::HEADER => WorkItemSignature::of($turn, 'secret'),
        ], $turn);

        $others = \SWOOLE_HOOK_ALL & ~curlHookMask();
        foreach ([
            'call, cURL hooks' => [curlHookMask(), $call],
            'call, other hooks' => [$others, $call],
            'task, other hooks' => [$others, static fn(): string => Concurrent::all($block)[0]],
            'race, other hooks' => [$others, static fn(): string => Concurrent::race($block)],
            'workflow, other hooks' => [$others, static fn(): int => $app->handle($request)->getStatusCode()],
            'workflow, no hooks' => [0, static fn(): int => $app->handle($request)->getStatusCode()],
        ] as $title => [$hooks, $run]) {
            Runtime::setHookFlags($hooks);
            try {
                $answers[$title] = $run();
            } catch (\LogicException $refused) {
                $answers[$title] = str_contains($refused->getMessage(), 'hook_flags') ? 'refused' : $refused->getMessage();
            } finally {
                Runtime::setHookFlags(0);
            }
        }
    });

    return [
        'ok' =>
            leakedCount() === 0
                && $answers === [
                    'call, cURL hooks' => 'refused',
                    'call, other hooks' => 'k1',
                    'task, other hooks' => 'refused',
                    'race, other hooks' => 'refused',
                    'workflow, other hooks' => 500,
                    'workflow, no hooks' => 200,
                ],
        'answers' => $answers,
    ];
}

/**
 * A workflow that waits in an endless loop ends only its worker process: it says so once, and the server starts another worker.
 *
 * @return array<string, mixed>
 */
function endlessWorkflow(): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $address = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    putenv('APP_API_TOKEN=secret');
    // A pipe that is full stops a loop that writes, so a failure of this case cannot fill the disk.
    $server = proc_open(
        [PHP_BINARY, __DIR__ . '/server.php', explode(':', $address)[1]],
        [['null'], ['pipe', 'w'], ['redirect', 1]],
        $pipes,
    );
    $isHealthy = static function (float $seconds) use ($address): bool {
        $giveUp = microtime(true) + $seconds;
        do {
            $answer = @file_get_contents("http://{$address}/healthz", context: stream_context_create(['http' => ['timeout' => 1]]));
            usleep(20_000);
        } while ($answer === false && microtime(true) < $giveUp);

        return $answer !== false;
    };
    try {
        $started = $isHealthy(10);
        $turn = new Codec()->encode('WorkItem', ['workflowRequest' => [
            'instanceId' => 'order-1',
            'newEvents' => [['eventId' => -1, 'executionStarted' => ['name' => 'Endless']]],
        ]]);
        $begin = microtime(true);
        try {
            new HttpExecutor(AppTransport::to("http://{$address}/", 10.0), 'secret', new NullLogger())
                ->execute($turn, static fn(): bool => false); // no second attempt
            $outcome = 'answered';
        } catch (DaprException $failure) {
            $outcome = $failure::class;
        }
        $wall = round(microtime(true) - $begin, 3);
        $goesOn = $isHealthy(5);
        usleep(200_000); // the other worker may have answered before the new one has started
    } finally {
        proc_terminate($server);
        $log = (string) stream_get_contents($pipes[1], 1_000_000);
        fclose($pipes[1]);
        proc_close($server);
    }
    $messages = substr_count($log, 'Workflow order-1 waits in an endless loop');
    $workers = substr_count($log, 'worker started');

    return [
        'ok' => $started && $outcome === SidecarUnavailable::class && $wall < 9 && $goesOn && $messages === 1 && $workers === 3,
        'wall' => $wall,
        'outcome' => $outcome,
        'server_goes_on' => $goesOn,
        'messages' => $messages,
        'workers_started' => $workers,
    ];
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
    HostDriver::setWaiter(null);
    if (extension_loaded('swoole')) {
        Timer::clearAll();
    }
}
if (failures() !== []) {
    $result = ['ok' => false, 'errors' => array_slice(failures(), 0, 3)] + $result;
}
echo 'RESULT ', json_encode($result === [] ? ['ok' => false] : $result), "\n";
exit(0);
