<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Workflow\Internal\Task\TaskResolution;
use DateTimeImmutable;

/**
 * Where a replay stands in time: the time that the workflow sees, and whether it repeats what an earlier turn has done.
 *
 * @internal
 */
final class ReplayClock
{
    /** Position of the latest history event that the workflow has seen the outcome of. */
    private int $resumedThrough = -1;

    /**
     * @param ?DateTimeImmutable $now start of the workflow; null for a history without any timestamp
     */
    public function __construct(
        private ?DateTimeImmutable $now = null,
        public private(set) bool $isReplaying = false,
    ) {}

    /**
     * The time of the turn in which the latest resumed task completed, or the workflow start time before any task. The
     * clock of the system only for a history without any timestamp.
     */
    public function now(): DateTimeImmutable
    {
        return $this->now ??= new DateTimeImmutable('now');
    }

    /**
     * The workflow goes on with a task that was resolved at `$at`. Awaiting an older result cannot rewind the clock or
     * the replay flag.
     */
    public function resumeAt(?TaskResolution $at): void
    {
        if ($at === null || $at->order <= $this->resumedThrough) {
            return;
        }
        $this->resumedThrough = $at->order;
        $this->now = max($this->now, $at->time); // null counts as earlier than any time
        $this->isReplaying = $at->replay;
    }

    /**
     * The workflow has ended or waits, so whatever still asks (such as its output while it is encoded) is new.
     */
    public function stopReplaying(): void
    {
        $this->isReplaying = false;
    }
}
