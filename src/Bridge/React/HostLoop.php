<?php

declare(strict_types=1);

namespace Dapr\Bridge\React;

use Dapr\Concurrency\Scheduler;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;

/**
 * Falls back to the scheduler's pump loop only when no PHP Fiber is active. Raw `new \Fiber` instances are suspended on
 * React's event loop and resume only while it runs. Use `DaprHttpClient::fromEnvironment(selectTimeout: 0.0)` so
 * pumping never blocks the loop.
 */
final class HostLoop
{
    private ?TimerInterface $timer = null;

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
     * Restores the default blocking waiter and cancels the timer. Call after all groups have settled.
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
