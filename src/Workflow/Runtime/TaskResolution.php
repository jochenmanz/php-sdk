<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Where a task resolved in history: the history event that completed or failed it.
 *
 * `order` is the event's position in the folded history, and `turn` counts the sidecar
 * deliveries (`workflowStarted`) up to that event. The executor resumes the orchestrator's clock,
 * replay flag and logical turn from it.
 */
final readonly class TaskResolution
{
    public function __construct(
        public ?\DateTimeImmutable $time,
        public bool $replay,
        public int $order,
        public int $turn,
    ) {}
}
