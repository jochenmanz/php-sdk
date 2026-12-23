<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

use Dapr\Workflow\TaskKind;

/**
 * An event that records what the workflow asked for at one sequence ID.
 *
 * @internal
 */
interface TaskEvent extends HistoryEventData
{
    public int $taskId { get; }

    public function kind(): TaskKind;

    /** The name the replay has to repeat, or null when the sidecar recorded none. */
    public function recordedName(): ?string;
}
