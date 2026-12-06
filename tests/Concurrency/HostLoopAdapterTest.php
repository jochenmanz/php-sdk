<?php

declare(strict_types=1);

use Dapr\Bridge\Amp\HostLoop as AmpHostLoop;
use Dapr\Bridge\React\HostLoop as ReactHostLoop;
use Dapr\Bridge\Swoole\HostLoop as SwooleHostLoop;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;

/**
 * The thin host adapters of {@see \Dapr\Bridge\Amp}, {@see \Dapr\Bridge\React} and {@see \Dapr\Bridge\Swoole}: each
 * installs the scheduler waiter and pumps {@see Scheduler::pump()} from its own loop's timer.
 *
 * The tests that need a host library skip when it is missing, so the suite runs without the host-specific Composer
 * packages. The examples under `examples/{amp,react,swoole}` exercise the same adapters against a real sidecar in CI.
 */
final class HostLoopAdapterTest extends TestCase
{
    /** @var list<VirtualSidecar> keeps the weakly held tickers alive for the length of the test */
    private array $sidecars = [];

    #[\Override]
    protected function tearDown(): void
    {
        Scheduler::get()->setWaiter(null);
        self::assertSame(0, Scheduler::get()->liveTasks(), 'no task outlives its group');
    }

    public function testAmpHostLoopPumpsTheSchedulerFromARevoltTimer(): void
    {
        if (!function_exists('Amp\async')) {
            self::markTestSkipped('amphp/amp is not installed');
        }

        [$state, $sidecar] = $this->sidecar();
        $loop = new AmpHostLoop();
        $loop->install();

        try {
            $result = \Amp\async(static fn(): array => Concurrent::all(
                static fn(): string => $state->get('s', 'a')->key,
                static fn(): string => $state->get('s', 'b')->key,
            ))->await();
            $observed = ['ticks' => $loop->ticks, 'running' => $loop->running()];
        } finally {
            $loop->stop();
        }

        self::assertSame(['a', 'b'], $result);
        self::assertSame(0, $sidecar->blockingWaits, 'both calls suspended instead of blocking');
        self::assertGreaterThan(0, $observed['ticks'] ?? 0, 'the Revolt timer pumped the scheduler');
        self::assertFalse($observed['running'] ?? true, 'the timer stops once nothing is pending');
        self::assertFalse($loop->running(), 'stop() leaves no timer behind');
    }

    public function testReactHostLoopPumpsTheSchedulerFromAPeriodicTimer(): void
    {
        if (!function_exists('React\Async\async') || !class_exists(\React\EventLoop\Loop::class)) {
            self::markTestSkipped('react/async and react/event-loop are not installed');
        }

        [$state, $sidecar] = $this->sidecar();
        $loop = new ReactHostLoop();
        $loop->install();

        try {
            $result = \React\Async\await(
                \React\Async\async(static fn(): array => Concurrent::all(
                    static fn(): string => $state->get('s', 'a')->key,
                    static fn(): string => $state->get('s', 'b')->key,
                ))(),
            );
            $observed = ['ticks' => $loop->ticks, 'running' => $loop->running()];
        } finally {
            $loop->stop();
        }

        self::assertSame(['a', 'b'], $result);
        self::assertSame(0, $sidecar->blockingWaits, 'both calls suspended instead of blocking');
        self::assertGreaterThan(0, $observed['ticks'] ?? 0, 'the React timer pumped the scheduler');
        self::assertFalse($observed['running'] ?? true, 'the timer stops once nothing is pending');
        self::assertFalse($loop->running(), 'stop() leaves no timer behind');
    }

    public function testSwooleHostLoopPumpsTheSchedulerFromATimerTick(): void
    {
        if (!extension_loaded('swoole') || !class_exists(\Swoole\Coroutine::class)) {
            self::markTestSkipped('the swoole extension is not installed');
        }

        [$state] = $this->sidecar();
        $loop = new SwooleHostLoop();
        $loop->install();
        $result = null;

        try {
            \Swoole\Coroutine\run(static function () use ($state, &$result): void {
                $result = Concurrent::all(
                    static fn(): string => $state->get('s', 'a')->key,
                    static fn(): string => $state->get('s', 'b')->key,
                );
            });
            $observed = ['ticks' => $loop->ticks, 'running' => $loop->running()];
        } finally {
            $loop->stop();
        }

        self::assertSame(['a', 'b'], $result);
        self::assertGreaterThan(0, $observed['ticks'] ?? 0, 'the Swoole timer pumped the scheduler');
        self::assertFalse($observed['running'] ?? true, 'the timer stops once nothing is pending');
        self::assertFalse($loop->running(), 'stop() leaves no timer behind');
    }

    public function testInstallOutsideTheHostLoopFallsBackToTheBlockingPump(): void
    {
        if (!function_exists('Amp\async')) {
            self::markTestSkipped('amphp/amp is not installed');
        }

        [$state] = $this->sidecar();
        $loop = new AmpHostLoop();
        $loop->install();

        try {
            // the main fiber is not on Revolt, so the waiter returns early and all() pumps by itself
            $keys = Concurrent::all(
                static fn(): string => $state->get('s', 'a')->key,
                static fn(): string => $state->get('s', 'b')->key,
            );
            self::assertSame(['a', 'b'], $keys);
            self::assertFalse($loop->running(), 'the timer was never needed');
        } finally {
            $loop->stop();
        }
    }

    public function testSwooleHostLoopWakesTheWholeSettledBatch(): void
    {
        $loop = new SwooleHostLoop();
        $woken = [];

        $first = new FakeSwooleChannel(function () use ($loop, &$woken): void {
            $woken[] = 'first';
            // what a caller's cleanup does after all() returns; it clears the adapter's queue
            $loop->stop();
        });
        $second = new FakeSwooleChannel(function () use (&$woken): void {
            $woken[] = 'second';
        });

        $ready = new \ReflectionProperty(SwooleHostLoop::class, 'ready');
        $ready->setValue($loop, [$first, $second]);

        new \ReflectionMethod(SwooleHostLoop::class, 'dispatchReady')->invoke($loop);

        self::assertSame(['first', 'second'], $woken, 'a wake that stops the loop must not drop the rest of the batch');
    }

    /**
     * @return array{StateHandler, VirtualSidecar}
     */
    private function sidecar(): array
    {
        $sidecar = new VirtualSidecar(['a' => 2, 'b' => 1]);
        Scheduler::get()->attach($sidecar);
        $this->sidecars[] = $sidecar;

        return [new StateHandler($sidecar), $sidecar];
    }
}

/** A stand-in for `Swoole\Coroutine\Channel` that needs no extension: it runs a callback instead of waking a coroutine. */
final class FakeSwooleChannel
{
    /**
     * @param \Closure(): void $onPush
     */
    public function __construct(
        private readonly \Closure $onPush,
    ) {}

    public function push(mixed $data): bool
    {
        ($this->onPush)();

        return true;
    }
}
