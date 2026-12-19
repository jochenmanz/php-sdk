<?php

declare(strict_types=1);

namespace Dapr\Bridge\Amp;

use Dapr\Concurrency\Scheduler;
use Revolt\EventLoop;

/**
 * Drives the SDK's {@see Scheduler} from the Revolt event loop that Amp v3 runs on.
 *
 * `install()` installs a waiter that suspends a top-level `Concurrent::all()` on a Revolt suspension instead of
 * blocking, and pumps the scheduler from a 5 ms timer while a group is pending. `stop()` restores the default blocking
 * loop.
 *
 * ```php
 * $loop = new HostLoop();
 * $loop->install(); // once per process, before the first Concurrent::all()
 *
 * try {
 *     $result = \Amp\async(static fn(): array => \Dapr\Concurrency\Concurrent::all(
 *         fn() => $client->state->get('statestore', 'user'),
 *         fn() => $client->state->get('statestore', 'cart'),
 *     ))->await();
 * } finally {
 *     $loop->stop(); // after the last call has returned
 * }
 * ```
 *
 * The waiter falls back to the scheduler's own pump loop only when the call has no current PHP Fiber. A raw
 * `new \Fiber` is one, so it is suspended on Revolt and resumes only while that loop runs. Use a client built with
 * `DaprHttpClient::fromEnvironment(selectTimeout: 0.0)` so a pump never blocks the loop.
 *
 * Requires `amphp/amp`.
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

    /** How many times the periodic timer has pumped the scheduler. */
    public private(set) int $ticks = 0;

    /**
     * Installs the waiter and starts the timer on the first call of {@see Scheduler::all()}.
     */
    public function install(): void
    {
        Scheduler::get()->setWaiter(function (\Closure $whenSettled): void {
            if (\Fiber::getCurrent() === null) {
                return; // not on the Revolt loop: the scheduler pumps by itself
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

    /** Whether the periodic timer is still pumping the scheduler. */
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
