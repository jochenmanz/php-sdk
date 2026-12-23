<?php

declare(strict_types=1);

namespace Dapr\Bridge\Amp;

use Dapr\Concurrency\Scheduler;
use Revolt\EventLoop;

/**
 * Falls back to the scheduler's pump loop only when no PHP Fiber is active. Raw `new \Fiber` instances are suspended on
 * Revolt and resume only while its event loop runs. Use `DaprHttpClient::fromEnvironment(selectTimeout: 0.0)` so
 * pumping never blocks the loop.
 */
final class HostLoop
{
    private ?string $timer = null;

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
            $settled = false;
            $suspension = EventLoop::getSuspension();
            $whenSettled(static function () use (&$settled, $suspension): void {
                $settled = true;
                $suspension->resume();
            });
            $this->ensureTimer();
            if (!$settled) {
                $suspension->suspend();
            }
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
        $this->timer = EventLoop::repeat($this->period, function (): void {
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
        EventLoop::cancel($this->timer);
        $this->timer = null;
    }
}
