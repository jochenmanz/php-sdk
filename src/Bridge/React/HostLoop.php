<?php

declare(strict_types=1);

namespace Dapr\Bridge\React;

use Dapr\Concurrency\HostDriver;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;

/**
 * Falls back to the scheduler's pump loop only when no PHP Fiber is active. Raw `new \Fiber` instances are suspended on
 * React's event loop and resume only while it runs.
 *
 * @experimental the scheduler behind it may be replaced in a minor release
 */
final class HostLoop
{
    private ?TimerInterface $timer = null;

    public function __construct(
        private readonly float $period = 0.005,
    ) {}

    /** @internal */
    public private(set) int $ticks = 0;

    public function install(): void
    {
        HostDriver::setWaiter(function (\Closure $whenSettled): void {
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
        HostDriver::setWaiter(null);
        $this->cancelTimer();
    }

    /** @internal */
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
            HostDriver::pump();
            if (HostDriver::isIdle()) {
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
