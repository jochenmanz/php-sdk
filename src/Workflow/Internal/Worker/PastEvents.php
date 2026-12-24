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
     * @param int $bytes about how much memory the events take
     * @param bool $isRerun whether the instance repeats another one, whose execution ID it then has
     */
    private function __construct(
        public array $events,
        private array $versions,
        public int $bytes,
        public bool $isRerun = false,
    ) {}

    /** Memory of an event without its payload */
    private const int EVENT = 750;

    /**
     * @param list<array<string, mixed>> $messages
     */
    public static function of(array $messages): self
    {
        return new self([], [], 0)->followedBy($messages);
    }

    /**
     * @param list<array<string, mixed>> $messages
     */
    public function followedBy(array $messages): self
    {
        $versions = array_filter(
            $messages,
            static fn(array $event): bool => isset($event['workflowStarted']['version']),
        );

        return new self(
            [...$this->events, ...array_map(HistoryEventMapper::map(...), $messages)],
            [...$this->versions, ...array_values($versions)],
            $this->bytes + self::size($messages),
            $this->isRerun || array_any($messages, self::startsRerun(...)),
        );
    }

    /**
     * @param list<array<string, mixed>> $messages
     */
    private static function size(array $messages): int
    {
        $size = count($messages) * self::EVENT;
        foreach ($messages as $message) {
            $size += self::textSize($message);
        }

        return $size;
    }

    private static function textSize(array $message): int
    {
        $size = 0;
        // @mago-expect analysis:mixed-assignment — fields have any type
        foreach ($message as $value) {
            if (is_string($value)) {
                $size += strlen($value);
            } elseif (is_array($value)) {
                $size += self::textSize($value);
            }
        }

        return $size;
    }

    /**
     * Dapr marks the step from which a rerun goes on.
     *
     * @param array<string, mixed> $message
     */
    private static function startsRerun(array $message): bool
    {
        return array_any(
            $message,
            static fn(mixed $event): bool => is_array($event) && array_key_exists('rerunParentInstanceInfo', $event),
        );
    }

    public function version(): WorkflowVersion
    {
        return WorkflowVersion::recordedIn($this->versions);
    }
}
