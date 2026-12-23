<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * @internal
 */
enum WorkerPhase
{
    case Idle;

    /** Asked to stop before it ran, such as by a signal: the next run returns at once. */
    case StopPending;

    case Running;

    /** Finishes the work in progress and takes no more. */
    case Stopping;
}
