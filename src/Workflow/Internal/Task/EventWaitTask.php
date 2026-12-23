<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

use Dapr\Workflow\Task;
use Dapr\Workflow\TaskKind;

/**
 * A wait for an external event, optionally bounded by a timeout timer.
 *
 * It resolves when its event is raised or when the timeout timer fires, whichever has the earlier history position.
 * Without a timeout it takes no sequence ID: its `taskId` is -1, as it always was.
 *
 * @internal
 */
final class EventWaitTask extends Task
{
    /**
     * @param ?int $timeoutTaskId Sequence ID of the timeout timer, or null for a wait with no timeout
     */
    public function __construct(
        string $eventName,
        public private(set) ?int $timeoutTaskId,
        public readonly ?\DateTimeImmutable $deadline = null,
    ) {
        parent::__construct($timeoutTaskId ?? -1, TaskKind::Event, $eventName);
    }

    public function arm(int $timer): void
    {
        $this->timeoutTaskId ??= $timer;
    }
}
