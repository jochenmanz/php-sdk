<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\History;

/**
 * One event of an orchestration's history, as the executor replays it: what happened and when the sidecar
 * recorded it.
 *
 * `HistoryEventMapper` reads the sidecar's messages into this contract and `HistoryEventArrays` reads the array
 * format that `OrchestrationExecutor::execute()` has always accepted. Nothing else builds events.
 */
final readonly class HistoryEvent
{
    public function __construct(
        public HistoryEventData $data,
        public ?\DateTimeImmutable $timestamp = null,
    ) {}
}
