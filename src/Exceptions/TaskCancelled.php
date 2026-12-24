<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Dapr\Client\ConfigurationSubscription;

/**
 * Thrown into a task cancelled by {@see \Dapr\Concurrency\Concurrent::all()} or
 * {@see \Dapr\Concurrency\Concurrent::race()} at the call it is suspended on, or at its next
 * one, so `finally` blocks run.
 * It is an `\Error`, so neither `catch (DaprException)` nor a library that catches `\Exception` swallows it.
 *
 * Cleanup code (including further sidecar calls) may run before returning, though the task's result is discarded:
 * `all()` rethrows the originating failure and `race()` returns the winner.
 */
final class TaskCancelled extends \Error implements DaprThrowable
{
    /**
     * @internal
     *
     * @param ConfigurationSubscription|null $orphanedSubscription configuration subscription registered by the sidecar
     *        while the task was being cancelled that could not be unsubscribed (see `getPrevious()` for the reason)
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
