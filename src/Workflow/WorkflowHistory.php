<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/** Full persisted history in sidecar order. Event IDs are not array offsets. */
final readonly class WorkflowHistory
{
    /** @param list<WorkflowHistoryEvent> $events */
    public function __construct(
        public string $instanceId,
        public array $events,
    ) {}
}
