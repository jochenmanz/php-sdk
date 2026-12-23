<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\History\HistoryEventMapper;

/**
 * The history of an instance before its current turn, ready for the replay.
 *
 * @internal
 */
final readonly class PastEvents
{
    /**
     * @param list<HistoryEvent> $events
     * @param list<array<string, mixed>> $versions the messages that say which code has run
     * @param int $bytes size of the messages, a measure for the memory that the events take
     */
    private function __construct(
        public array $events,
        private array $versions,
        public int $bytes,
    ) {}

    /**
     * @param list<array<string, mixed>> $messages
     */
    public static function of(array $messages, int $bytes = 0): self
    {
        return new self([], [], 0)->followedBy($messages, $bytes);
    }

    /**
     * @param list<array<string, mixed>> $messages
     */
    public function followedBy(array $messages, int $bytes): self
    {
        $versions = array_filter(
            $messages,
            static fn(array $event): bool => isset($event['workflowStarted']['version']),
        );

        return new self(
            [...$this->events, ...array_map(HistoryEventMapper::map(...), $messages)],
            [...$this->versions, ...array_values($versions)],
            $this->bytes + $bytes,
        );
    }

    public function version(): WorkflowVersion
    {
        return WorkflowVersion::recordedIn($this->versions);
    }
}
