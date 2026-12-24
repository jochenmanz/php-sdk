<?php

declare(strict_types=1);

namespace Dapr\Concurrency;

use Dapr\Concurrency\Internal\Await;
use Dapr\Concurrency\Internal\Context;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\TaskCancelled;

/**
 * Fiber-based concurrency primitives for running SDK calls concurrently on a single thread.
 *
 * Outside a group, client methods block normally. Operations that cannot be polled (streamed responses and PSR-7
 * request bodies) block the group while in flight; see `docs/concurrency.md`.
 */
final class Concurrent
{
    private function __construct() {}

    /**
     * Runs closures concurrently and returns their results keyed by argument position or name regardless of
     * completion order. Nested `all()` calls share the same scheduler and run together.
     *
     * The first failure cancels all siblings and descendants: pending calls are aborted and {@see TaskCancelled} is
     * thrown into them so `finally` blocks run. Once they finish, the first failure is rethrown and later failures
     * are discarded.
     *
     * A call that never settles holds the group open until the HTTP client timeout expires.
     *
     * @template T
     *
     * @param \Closure(): T ...$tasks
     *
     * @return array<array-key, T>
     */
    public static function all(\Closure ...$tasks): array
    {
        return Scheduler::get()->all($tasks);
    }

    /**
     * Runs closures concurrently and returns the result of the first one to succeed. Remaining tasks and their
     * descendants are cancelled as on an `all()` failure ({@see TaskCancelled} is thrown so `finally` blocks run);
     * the winner is returned once cleanup finishes.
     *
     * A failure before any success cancels remaining tasks and is rethrown once they finish. A success that arrives
     * first wins even if a slower sibling would later fail.
     *
     * Requires at least one closure (throws `\InvalidArgumentException` if empty) and nests like `all()`.
     *
     * @template T
     *
     * @param \Closure(): T ...$tasks
     *
     * @return T
     */
    public static function race(\Closure ...$tasks): mixed
    {
        // @mago-expect analysis:mixed-return-statement — closures share an untyped Group, erasing T
        return Scheduler::get()->race($tasks);
    }

    /**
     * Pauses execution for `$seconds`. Inside a group, only the calling task suspends while siblings proceed;
     * cancellation throws {@see TaskCancelled} immediately. Outside a group, falls back to `usleep()`.
     *
     * @param float $seconds finite duration between 0 and the maximum `usleep()` duration (~292,000 years)
     *
     * @throws \InvalidArgumentException when `$seconds` is negative, infinite, NaN, or exceeds `usleep()` range
     */
    public static function delay(float $seconds): void
    {
        if (is_nan($seconds) || $seconds < 0 || $seconds > (PHP_INT_MAX / 1e6)) {
            throw new \InvalidArgumentException(
                'A delay must be between 0 and the longest sleep PHP can express, got '
                . var_export($seconds, true)
                . ' seconds.',
            );
        }
        $scheduler = Scheduler::get();
        $task = $scheduler->suspendable();
        if ($task === null) {
            if ($seconds > 0) {
                usleep(max(0, (int) round($seconds * 1e6)));
            }

            return;
        }
        if ($seconds > 0) {
            Await::suspendTask($task, $scheduler->delay($seconds));
        }
    }

    /**
     * Binds a closure to the actor call or trace that the current fiber works for. The closures of {@see all()} and
     * {@see race()} have it already; a fiber that you or a library start does not:
     *
     *     $future = \Amp\async(Concurrent::bind(fn() => $client->actor->invoke($actor, 'work')));
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return \Closure(): T
     */
    public static function bind(\Closure $work): \Closure
    {
        $context = new Context();

        return static fn(): mixed => $context->run($work);
    }
}
