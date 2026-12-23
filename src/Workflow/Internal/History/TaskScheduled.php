<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

use Dapr\Workflow\TaskKind;

/**
 * The sidecar scheduled an activity at this sequence ID. `taskExecutionId` is empty when it recorded none.
 *
 * @internal
 */
final readonly class TaskScheduled implements TaskEvent
{
    public function __construct(
        public int $taskId,
        public string $name,
        public string $taskExecutionId = '',
    ) {}

    #[\Override]
    public function kind(): TaskKind
    {
        return TaskKind::Activity;
    }

    #[\Override]
    public function recordedName(): ?string
    {
        return $this->name === '' ? null : $this->name;
    }
}
