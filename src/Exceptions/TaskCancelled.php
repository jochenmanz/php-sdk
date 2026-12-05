<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * Thrown into a task that a {@see \Dapr\Concurrency\Concurrent::all()} group cancelled, at the call it was suspended
 * on, so its `finally` blocks run. It is not a {@see DaprException}: `catch (DaprException)` never swallows it.
 *
 * Code that catches it may finish its cleanup, including further sidecar calls, but its result is discarded and the
 * group rethrows the failure that caused the cancellation.
 */
final class TaskCancelled extends \Exception implements DaprThrowable
{
    public function __construct()
    {
        parent::__construct('The task was cancelled because a sibling task failed.');
    }
}
