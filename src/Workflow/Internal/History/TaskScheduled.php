<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * The sidecar scheduled an activity at this sequence ID. `taskExecutionId` is empty when it recorded none.
 *
 * @internal
 */
final readonly class TaskScheduled implements HistoryEventData
{
    public function __construct(
        public int $taskId,
        public string $name,
        public string $taskExecutionId = '',
    ) {}
}
