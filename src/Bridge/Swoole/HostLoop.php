<?php

declare(strict_types=1);

namespace Dapr\Bridge\Swoole;

use Dapr\Concurrency\Scheduler;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Timer;

/**
 * Drives the SDK's {@see Scheduler} from a Swoole timer inside a coroutine.
 *
 * `install()` installs a waiter that suspends a top-level `Concurrent::all()` on a `Swoole\Coroutine\Channel` instead
 * of blocking, and pumps the scheduler from a 5 ms `Swoole\Timer::tick()` while a group is pending. `stop()` restores
 * the default blocking loop.
 *
 * ```php
 * $loop = new HostLoop();
 * $loop->install(); // once per process, before the first Concurrent::all()
 *
 * try {
 *     $result = null;
 *     \Swoole\Coroutine\run(static function () use ($client, &$result): void {
 *         $result = \Dapr\Concurrency\Concurrent::all(
 *             fn() => $client->state->get('statestore', 'user'),
 *             fn() => $client->state->get('statestore', 'cart'),
 *         );
 *     });
 * } finally {
 *     $loop->stop(); // after the last call has returned
 * }
 * ```
 *
 * The waiter falls back to the scheduler's own pump loop only when the call runs outside a coroutine, or when Swoole
 * refuses the timer. Use a client built with `DaprHttpClient::fromEnvironment(selectTimeout: 0.0)` so a pump never
 * blocks the worker.
 *
 * Swoole's cURL hooks (`SWOOLE_HOOK_CURL`, and `SWOOLE_HOOK_NATIVE_CURL` when built with it) break Guzzle 8: keep both
 * off, for example `Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL & ~(SWOOLE_HOOK_CURL | SWOOLE_HOOK_NATIVE_CURL)])`.
 *
 * Requires `ext-swoole`.
 */
final class HostLoop
{
    /** @var list<Channel> channels of suspended callers, woken after the next pump */
    private array $ready = [];
    private ?int $timer = null;

    /**
     * @param float $period seconds between two scheduler pumps; Swoole timers take whole milliseconds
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
            if (Coroutine::getCid() < 0) {
                return; // not in a coroutine: the scheduler pumps by itself
            }
            $channel = new Channel(1);
            if (!$this->ensureTimer()) {
                return; // no timer: the scheduler falls back to pumping by itself
            }
            $whenSettled(function () use ($channel): void {
                $this->ready[] = $channel;
            });
            $channel->pop();
        });
    }

    /**
     * Restores the default blocking waiter and clears the timer. Call it once no group is running.
     */
    public function stop(): void
    {
        Scheduler::get()->setWaiter(null);
        if ($this->timer !== null) {
            Timer::clear($this->timer);
            $this->timer = null;
        }
        $this->ready = [];
    }

    /** Whether the periodic timer is still pumping the scheduler. */
    public function running(): bool
    {
        return $this->timer !== null;
    }

    /**
     * @return bool whether a timer is registered; false when Swoole refused it, so the caller must not wait
     */
    private function ensureTimer(): bool
    {
        if ($this->timer !== null) {
            return true;
        }
        $timer = Timer::tick(max(1, (int) round($this->period * 1000)), function (): void {
            ++$this->ticks;
            $scheduler = Scheduler::get();
            $scheduler->pump();
            if ($scheduler->liveTasks() === 0 && $scheduler->inFlight() === 0 && $this->timer !== null) {
                Timer::clear($this->timer);
                $this->timer = null;
            }
            $this->dispatchReady();
        });
        if ($timer === false) {
            return false;
        }
        $this->timer = $timer;

        return true;
    }

    /**
     * Wakes every caller whose group settled. The whole batch is taken first: resuming the first caller runs its code
     * after `all()`, and a {@see stop()} there clears the queue, which must not drop the remaining callers.
     */
    private function dispatchReady(): void
    {
        $ready = $this->ready;
        $this->ready = [];
        foreach ($ready as $channel) {
            $channel->push(true);
        }
    }
}
