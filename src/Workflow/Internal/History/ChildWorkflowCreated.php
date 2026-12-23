<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * The sidecar created a child workflow at this sequence ID.
 *
 * @internal
 */
final readonly class ChildWorkflowCreated implements HistoryEventData
{
    public function __construct(
        public int $taskId,
        public string $name,
    ) {}
}
