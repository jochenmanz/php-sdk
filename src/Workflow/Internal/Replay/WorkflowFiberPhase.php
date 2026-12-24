<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

/**
 * Where the {@see WorkflowFiber} of a turn stands.
 *
 * @internal
 */
enum WorkflowFiberPhase
{
    case Running;

    /** The turn is over. PHP runs the `finally` blocks that the workflow has not reached yet. */
    case Closing;
    case Closed;
}
