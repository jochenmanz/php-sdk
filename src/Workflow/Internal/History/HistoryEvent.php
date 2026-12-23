<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * One event of an orchestration's history, as the executor replays it: what happened and when the sidecar
 * recorded it.
 *
 * `HistoryEventMapper` builds it from the sidecar's messages.
 *
 * @internal
 */
final readonly class HistoryEvent
{
    public function __construct(
        public HistoryEventData $data,
        public ?\DateTimeImmutable $timestamp = null,
    ) {}
}
