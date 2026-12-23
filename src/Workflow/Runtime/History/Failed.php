<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\History;

use Dapr\Workflow\Runtime\FailureDetails;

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
