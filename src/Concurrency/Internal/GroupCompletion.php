<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * @internal
 */
enum GroupCompletion
{
    /** Every task must end; {@see \Dapr\Concurrency\Concurrent::all()} returns all results. */
    case All;
    /** {@see \Dapr\Concurrency\Concurrent::race()} returns the first success and cancels the other tasks. */
    case First;
}
