<?php

declare(strict_types=1);

namespace Dapr\Workflow;

class WorkflowState
{
    // @mago-expect lint:excessive-parameter-list
    public function __construct(
        public readonly string $instanceId,
        public readonly string $workflowName,
        public readonly WorkflowStatus $runtimeStatus,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $lastUpdatedAt,
        public readonly array $properties = [],
    ) {}
}
