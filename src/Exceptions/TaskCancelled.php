<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Dapr\Client\ConfigurationSubscription;

/**
 * Thrown into a task that a {@see \Dapr\Concurrency\Concurrent::all()} group or a
 * {@see \Dapr\Concurrency\Concurrent::race()} cancelled, at the call it was suspended on, so its `finally` blocks run.
 * It is not a {@see DaprException}: `catch (DaprException)` never swallows it.
 *
 * Code that catches it may finish its cleanup, including further sidecar calls, but its result is discarded: an
 * `all()` group rethrows the failure that caused the cancellation, and a race returns the task that won.
 */
final class TaskCancelled extends \Exception implements DaprThrowable
{
    /**
     * @param ConfigurationSubscription|null $orphanedSubscription a configuration subscription that the sidecar
     *        registered while the task was being cancelled and that could not be unsubscribed: the previous exception
     *        says why. Unsubscribe it with this store and ID.
     */
    public function __construct(
        public readonly ?ConfigurationSubscription $orphanedSubscription = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            'The task was cancelled because another task in its group settled first.',
            previous: $previous,
        );
    }
}
