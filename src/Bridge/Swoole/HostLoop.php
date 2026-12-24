<?php

declare(strict_types=1);

namespace Dapr\Bridge\Swoole;

use Dapr\Concurrency\HostDriver;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Timer;

/**
 * Falls back to the scheduler's pump loop only outside a coroutine or when Swoole refuses to create the timer.
 *
 * Swoole's cURL hooks (`SWOOLE_HOOK_CURL` and `SWOOLE_HOOK_NATIVE_CURL`) replace the cURL functions the SDK relies on; keep both disabled:
 * `Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL & ~(SWOOLE_HOOK_CURL | SWOOLE_HOOK_NATIVE_CURL)])`.
 *
 * @experimental the scheduler behind it may be replaced in a minor release
 */
final class HostLoop
{
    /** @var list<Channel> */
    private array $ready = [];
    private ?int $timer = null;

    /**
     * @param float $period seconds between two scheduler pumps; Swoole timers take whole milliseconds
     */
    public function __construct(
        private readonly float $period = 0.005,
    ) {}

    /** @internal */
    public private(set) int $ticks = 0;

    public function install(): void
    {
        HostDriver::setWaiter(function (\Closure $whenSettled): void {
            if (Coroutine::getCid() < 0) {
                return;
            }
            $channel = new Channel(1);
            if (!$this->ensureTimer()) {
                return;
            }
            $whenSettled(function () use ($channel): void {
                $this->ready[] = $channel;
            });
            $channel->pop();
        });
    }

    /**
     * Restores the default blocking waiter and clears the timer. Call after all groups have settled.
     */
    public function stop(): void
    {
        HostDriver::setWaiter(null);
        if ($this->timer !== null) {
            Timer::clear($this->timer);
            $this->timer = null;
        }
        $this->ready = [];
    }

    /** @internal */
    public function running(): bool
    {
        return $this->timer !== null;
    }

    /**
     * @return bool whether a timer is active (`false` if Swoole refused it, so the caller must not wait)
     */
    private function ensureTimer(): bool
    {
        if ($this->timer !== null) {
            return true;
        }
        $timer = Timer::tick(max(1, (int) round($this->period * 1000)), function (): void {
            ++$this->ticks;
            HostDriver::pump();
            if (HostDriver::isIdle() && $this->timer !== null) {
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
     * Resumes all callers whose groups settled. Drains the queue first so a caller calling {@see stop()} after
     * `all()` does not drop remaining waiters.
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
