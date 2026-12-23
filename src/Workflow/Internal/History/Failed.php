<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

use Dapr\Workflow\FailureDetails;

/**
 * The activity or child workflow scheduled at `taskId` failed.
 *
 * @internal
 */
final readonly class Failed implements HistoryEventData
{
    public function __construct(
        public int $taskId,
        public FailureDetails $failure,
    ) {}
}
