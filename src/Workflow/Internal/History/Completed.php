<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * The task scheduled at `taskId` finished: an activity, a child workflow or a timer. A timer has no result.
 *
 * @internal
 */
final readonly class Completed implements HistoryEventData
{
    public function __construct(
        public int $taskId,
        public mixed $result = null,
    ) {}
}
