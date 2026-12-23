<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * A turn of the orchestration begins. Its event's timestamp is the orchestration time of everything that follows,
 * until the next turn.
 *
 * @internal
 */
final readonly class WorkflowStarted implements HistoryEventData
{
    /**
     * @param list<string> $patches patches that the workflow took for the first time in this turn
     */
    public function __construct(
        public array $patches = [],
    ) {}
}
