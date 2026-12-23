<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

/**
 * How a resolved task ended. A task that has no outcome is pending.
 *
 * @internal
 */
interface TaskOutcome
{
    /** The history event that resolved the task, or null for a task that needed none. */
    public function resolution(): ?TaskResolution;
}
