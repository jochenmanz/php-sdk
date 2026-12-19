<?php

declare(strict_types=1);

namespace Dapr\Bridge\React;

use Dapr\Concurrency\Scheduler;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;

/**
 * The waiter falls back to the scheduler's own pump loop only when the call has no current PHP Fiber. A raw
 * `new \Fiber` is one, so it is suspended on React's loop and resumes only while that loop runs. Use a client built
 * with `DaprHttpClient::fromEnvironment(selectTimeout: 0.0)` so a pump never blocks the loop.
 */
final class HostLoop
{
    private ?TimerInterface $timer = null;

    /**
     * @param float $period seconds between two scheduler pumps; keep it short
     */
    public function __construct(
        private readonly float $period = 0.005,
    ) {}

    public private(set) int $ticks = 0;

    public function install(): void
    {
        Scheduler::get()->setWaiter(function (\Closure $whenSettled): void {
            if (\Fiber::getCurrent() === null) {
                return;
            }
            $deferred = new Deferred();
            $whenSettled(static fn() => Loop::futureTick(static fn() => $deferred->resolve(null)));
            $this->ensureTimer();
            \React\Async\await($deferred->promise());
        });
    }

    /**
     * Restores the default blocking waiter and cancels the timer. Call it once no group is running.
     */
    public function stop(): void
    {
        Scheduler::get()->setWaiter(null);
        $this->cancelTimer();
    }

    public function running(): bool
    {
        return $this->timer !== null;
    }

    private function ensureTimer(): void
    {
        if ($this->timer !== null) {
            return;
        }
        $this->timer = Loop::addPeriodicTimer($this->period, function (): void {
            ++$this->ticks;
            $scheduler = Scheduler::get();
            $scheduler->pump();
            if ($scheduler->liveTasks() === 0 && $scheduler->inFlight() === 0) {
                $this->cancelTimer();
            }
        });
    }

    private function cancelTimer(): void
    {
        if ($this->timer === null) {
            return;
        }
        Loop::cancelTimer($this->timer);
        $this->timer = null;
    }
}
