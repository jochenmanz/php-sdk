<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * The sidecar started an independent workflow at this sequence ID.
 *
 * @internal
 */
final readonly class IndependentWorkflowStarted implements HistoryEventData
{
    public function __construct(
        public int $taskId,
        public string $instanceId,
    ) {}
}
