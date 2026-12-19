<?php

declare(strict_types=1);

namespace Dapr\Concurrency;

use Dapr\Exceptions\TaskCancelled;

/**
 * Runs sidecar calls concurrently on one thread. Every blocking client method (`$client->state->get()`) suspends the
 * task that called it instead of blocking, so the others make progress:
 *
 * ```php
 * [$user, $cart] = Concurrent::all(
 *     fn() => $client->state->get('store', 'user'),
 *     fn() => $client->state->get('store', 'cart'),
 * );
 * ```
 *
 * Outside a group the same methods simply wait, so existing blocking code is unchanged. A few calls always wait, which
 * holds up the group while they run (streamed responses and PSR-7 request bodies); `docs/client.md` lists them.
 */
final class Concurrent
{
    private function __construct() {}

    /**
     * Runs the closures at the same time and returns their results under the keys of the arguments (argument order
     * for positional ones, the names for named ones), whatever order they finished in. A closure may call `all()`
     * itself; the groups then run together.
     *
     * The first failure cancels every sibling and descendant: their pending calls are aborted and
     * {@see TaskCancelled} is thrown into them so `finally` blocks run. Once they have all ended, that first failure
     * is rethrown; later ones are discarded.
     *
     * A call that never answers keeps its group waiting: the HTTP client's timeout is what ends it.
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
     * Runs the closures at the same time and returns the result of the first one that succeeds. The other tasks, and
     * their descendants, are cancelled the same way a failure cancels an `all()` group ({@see TaskCancelled} is
     * thrown into them so `finally` blocks run); the group waits for their cleanup before returning the winner.
     *
     * A failure before any success cancels the remaining tasks and is rethrown once they have ended, like the first
     * failure of `all()`. A success that arrives first wins even when a slower sibling would have failed.
     *
     * `race()` needs at least one closure (`\InvalidArgumentException`) and nests like `all()`.
     *
     * @template T
     *
     * @param \Closure(): T ...$tasks
     *
     * @return T
     */
    public static function race(\Closure ...$tasks): mixed
    {
        // @mago-expect analysis:mixed-return-statement — the closures share one untyped Group, so T is erased there
        return Scheduler::get()->race($tasks);
    }

    /**
     * Pauses for the given time. Inside a group only the calling task pauses: the others go on, and a failure elsewhere
     * in the group cancels the delay at once ({@see TaskCancelled} is thrown at this call). Elsewhere it just sleeps.
     *
     * @param float $seconds a finite duration from 0 up to the longest pause `usleep()` can express (about 292,000
     *                       years)
     *
     * @throws \InvalidArgumentException for a negative, infinite or NaN duration, or one `usleep()` cannot express:
     *                                   such a delay would keep its group alive forever, or fail only at the sleep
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
     * Captures the SDK state of the current fiber for {@see Context::run()}.
     */
    public static function capture(): Context
    {
        return Context::current();
    }
}
