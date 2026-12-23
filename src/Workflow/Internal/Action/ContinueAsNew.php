<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

use Dapr\Workflow\Internal\History\HistoryEvent;

/**
 * The workflow restarts under the same instance ID with a new input.
 *
 * @internal
 */
final readonly class ContinueAsNew implements OrchestrationAction
{
    /**
     * @param list<HistoryEvent> $carriedEvents raised events that the next generation still has to receive
     */
    public function __construct(
        public mixed $newInput,
        public array $carriedEvents = [],
    ) {}

    /**
     * @param list<HistoryEvent> $events
     */
    public function carrying(array $events): self
    {
        return new self($this->newInput, $events);
    }
}
