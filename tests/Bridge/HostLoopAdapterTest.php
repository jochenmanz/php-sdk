<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge;

use Dapr\Bridge\Amp\HostLoop as AmpHostLoop;
use Dapr\Bridge\React\HostLoop as ReactHostLoop;
use Dapr\Bridge\Swoole\HostLoop as SwooleHostLoop;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Tests\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;

/**
 * The thin host adapters of {@see \Dapr\Bridge\Amp}, {@see \Dapr\Bridge\React} and {@see \Dapr\Bridge\Swoole}: each
 * installs the scheduler waiter and pumps {@see Scheduler::pump()} from its own loop's timer.
 *
 * The tests that need a host library skip when it is missing, so the suite runs without the host-specific Composer
 * packages. The suites under `tests/HostLoops/{amp,react,swoole}` exercise the same adapters against a local fixture server
 * in CI.
 */
final class HostLoopAdapterTest extends TestCase
{
    /** @var list<VirtualSidecar> retains weakly held tickers for the duration of the test */
    private array $sidecars = [];

    #[\Override]
    protected function tearDown(): void
    {
        Scheduler::get()->setWaiter(null);
        self::assertSame(0, Scheduler::get()->liveTasks(), 'No task should outlive its group');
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
        self::assertGreaterThan(0, $observed['ticks'] ?? 0, 'Revolt timer should pump the scheduler');
        self::assertFalse($observed['running'] ?? true, 'Timer should stop once idle');
        self::assertFalse($loop->running(), 'stop() cancels the timer');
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
        self::assertGreaterThan(0, $observed['ticks'] ?? 0, 'React timer should pump the scheduler');
        self::assertFalse($observed['running'] ?? true, 'Timer should stop once idle');
        self::assertFalse($loop->running(), 'stop() cancels the timer');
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
        self::assertGreaterThan(0, $observed['ticks'] ?? 0, 'Swoole timer should pump the scheduler');
        self::assertFalse($observed['running'] ?? true, 'Timer should stop once idle');
        self::assertFalse($loop->running(), 'stop() cancels the timer');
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
            // the main fiber is not on Revolt, so the waiter returns early and all() pumps the scheduler
            $keys = Concurrent::all(
                static fn(): string => $state->get('s', 'a')->key,
                static fn(): string => $state->get('s', 'b')->key,
            );
            self::assertSame(['a', 'b'], $keys);
            self::assertFalse($loop->running(), 'Timer should not start outside the host loop');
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
            $loop->stop();
        });
        $second = new FakeSwooleChannel(function () use (&$woken): void {
            $woken[] = 'second';
        });

        $ready = new \ReflectionProperty(SwooleHostLoop::class, 'ready');
        $ready->setValue($loop, [$first, $second]);

        new \ReflectionMethod(SwooleHostLoop::class, 'dispatchReady')->invoke($loop);

        self::assertSame(
            ['first', 'second'],
            $woken,
            'Stopping the loop during a wake must not drop remaining waiters',
        );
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
