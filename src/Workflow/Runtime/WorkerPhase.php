<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * @internal
 */
enum WorkerPhase
{
    case Idle;

    /** Stop requested before `run()` started (e.g., via signal); next `run()` returns immediately. */
    case StopPending;

    case Running;

    /** Draining in-flight work; no new work items are accepted. */
    case Stopping;
}
