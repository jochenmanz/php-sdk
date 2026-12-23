<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

/**
 * Where a task resolved in history: the history event that completed or failed it.
 *
 * `order` is the event's position in the folded history. The executor resumes the orchestrator's
 * clock and replay flag from it.
 *
 * @internal
 */
final readonly class TaskResolution
{
    public function __construct(
        public ?\DateTimeImmutable $time,
        public bool $replay,
        public int $order,
    ) {}
}
