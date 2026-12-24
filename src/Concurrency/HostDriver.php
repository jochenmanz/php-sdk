<?php

declare(strict_types=1);

namespace Dapr\Concurrency;

use Dapr\Concurrency\Internal\Scheduler;

/**
 * Lets a host event loop drive {@see Concurrent::all()} and {@see Concurrent::race()}, which otherwise poll in a loop
 * of their own and would block the host.
 *
 * The SDK ships adapters for Amp, ReactPHP and Swoole in `Dapr\Bridge`; use this class to connect another loop.
 *
 * @experimental the scheduler behind it may be replaced in a minor release
 */
final class HostDriver
{
    private function __construct() {}

    /**
     * Polls the calls in flight and advances every task that can continue. Call it from a short periodic timer.
     */
    public static function pump(): void
    {
        Scheduler::get()->pump();
    }

    /**
     * Whether no task is running and no call or delay is in flight, so that the timer may stop.
     */
    public static function isIdle(): bool
    {
        $scheduler = Scheduler::get();

        return $scheduler->liveTasks() === 0 && $scheduler->inFlight() === 0;
    }

    /**
     * Installs how a top-level `all()` or `race()` waits for its group, so that the host can suspend the caller while
     * its timer calls {@see pump()}. Pass `null` to restore the default blocking loop.
     *
     * The waiter receives `$whenSettled`: calling `$whenSettled($wake)` arranges for `$wake` to run from {@see pump()}
     * after the group has ended and Guzzle's promise queue has drained (or immediately if the group already ended).
     * `$wake` must schedule the host resumption through its own event loop rather than resuming synchronously inside
     * `pump()`. Every registered callback is invoked independently. If the waiter returns before the group settles —
     * for instance when called outside the host loop — the SDK falls back to its own loop.
     *
     * @param (?\Closure(\Closure(\Closure(): void): void): void) $waiter
     */
    public static function setWaiter(?\Closure $waiter): void
    {
        Scheduler::get()->setWaiter($waiter);
    }
}
