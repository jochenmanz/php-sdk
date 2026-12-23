<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

use Dapr\Workflow\TaskKind;

/**
 * The sidecar created a child workflow at this sequence ID.
 *
 * @internal
 */
final readonly class ChildWorkflowCreated implements TaskEvent
{
    public function __construct(
        public int $taskId,
        public string $name,
    ) {}

    #[\Override]
    public function kind(): TaskKind
    {
        return TaskKind::ChildWorkflow;
    }

    #[\Override]
    public function recordedName(): ?string
    {
        return $this->name === '' ? null : $this->name;
    }
}
