<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

use Dapr\Workflow\TaskKind;

/**
 * The sidecar created a timer at this sequence ID: a plain timer, an event timeout or a retry timer.
 * `origin` is empty in older histories.
 *
 * @internal
 */
final readonly class TimerCreated implements TaskEvent
{
    public function __construct(
        public int $taskId,
        public string $origin = '',
    ) {}

    #[\Override]
    public function kind(): TaskKind
    {
        return TaskKind::Timer;
    }

    #[\Override]
    public function recordedName(): ?string
    {
        return $this->origin === '' ? null : $this->origin;
    }
}
