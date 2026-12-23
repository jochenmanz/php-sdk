<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * The sidecar created a timer at this sequence ID: a plain timer, an event timeout or a retry timer.
 *
 * @internal
 */
final readonly class TimerCreated implements HistoryEventData
{
    public function __construct(
        public int $taskId,
        public string $origin = '',
    ) {}
}
