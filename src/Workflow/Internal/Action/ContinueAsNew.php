<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\Worker\JsonPayload;

/**
 * The workflow restarts under the same instance ID with a new input.
 *
 * @internal
 */
final readonly class ContinueAsNew implements OrchestrationAction
{
    public mixed $newInput;

    /**
     * @param list<HistoryEvent> $carriedEvents raised events that the next generation still has to receive
     */
    public function __construct(
        mixed $newInput,
        public array $carriedEvents = [],
    ) {
        // The workflow may change the object before the turn ends.
        $this->newInput = JsonPayload::snapshot($newInput);
    }

    /**
     * @param list<HistoryEvent> $events
     */
    public function carrying(array $events): self
    {
        return new self($this->newInput, $events);
    }
}
