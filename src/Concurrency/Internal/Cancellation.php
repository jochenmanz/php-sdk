<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * @internal
 */
enum Cancellation
{
    case None;
    /** Requested while running; the next wait throws instead of suspending. */
    case Requested;
    /** {@see \Dapr\Exceptions\TaskCancelled} was delivered; subsequent waits (e.g., cleanup) proceed normally. */
    case Delivered;
}
