<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

use Dapr\Workflow\TaskKind;

/**
 * The sidecar started an independent workflow at this sequence ID.
 *
 * @internal
 */
final readonly class IndependentWorkflowStarted implements TaskEvent
{
    public function __construct(
        public int $taskId,
        public string $instanceId,
    ) {}

    #[\Override]
    public function kind(): TaskKind
    {
        return TaskKind::IndependentWorkflow;
    }

    #[\Override]
    public function recordedName(): null
    {
        // The event does not name the workflow.
        return null;
    }
}
