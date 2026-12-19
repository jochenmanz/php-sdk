<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * @internal
 */
enum Cancellation
{
    case None;
    /** Asked for while the task was running: its next wait throws instead of suspending. */
    case Requested;
    /** {@see \Dapr\Exceptions\TaskCancelled} was thrown into the task. Later waits (cleanup calls) work normally. */
    case Delivered;
}
