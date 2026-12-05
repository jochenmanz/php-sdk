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
 * Outside a group the same methods simply wait, so existing blocking code is unchanged.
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
     * Captures the SDK state of the current fiber for {@see Context::run()}.
     */
    public static function capture(): Context
    {
        return Context::current();
    }
}
