<?php

declare(strict_types=1);

namespace Dapr\Bridge\Amp;

use Dapr\Concurrency\Scheduler;
use Revolt\EventLoop;

/**
 * The waiter falls back to the scheduler's own pump loop only when the call has no current PHP Fiber. A raw
 * `new \Fiber` is one, so it is suspended on Revolt and resumes only while that loop runs. Use a client built with
 * `DaprHttpClient::fromEnvironment(selectTimeout: 0.0)` so a pump never blocks the loop.
 */
final class HostLoop
{
    private ?string $timer = null;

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
