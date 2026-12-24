<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge;

use Dapr\Bridge\Amp\HostLoop as AmpHostLoop;
use Dapr\Bridge\React\HostLoop as ReactHostLoop;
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
