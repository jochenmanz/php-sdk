<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/** A persisted history event. Data uses the protocol's JSON field names and preserves event-specific fields. */
final readonly class WorkflowHistoryEvent
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public int $eventId,
        public string $type,
        public ?\DateTimeImmutable $timestamp,
        public array $data,
    ) {}
}
