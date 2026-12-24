<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Swoole;

use Dapr\Bridge\Swoole\HostLoop as SwooleHostLoop;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Tests\Mocks\VirtualSidecar;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Needs the Swoole extension, so `phpunit.xml` leaves it out; the workflow `swoole.yml` runs it. */
#[Group('swoole')]
final class HostLoopTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        Scheduler::get()->setWaiter(null);
        self::assertSame(0, Scheduler::get()->liveTasks(), 'No task should outlive its group');
    }

    public function testSwooleHostLoopPumpsTheSchedulerFromATimerTick(): void
    {
        $sidecar = new VirtualSidecar(['a' => 2, 'b' => 1]);
        Scheduler::get()->attach($sidecar);
        $state = new StateHandler($sidecar);
        \Swoole\Coroutine::set(['hook_flags' => 0]);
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
}
