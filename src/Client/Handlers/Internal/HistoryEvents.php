<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Dapr\Workflow\HistoryEvent;

/**
 * Reads the `HistoryEvent` messages of the sidecar.
 *
 * @phpstan-type Text array{value: string}
 *
 * @internal
 */
final class HistoryEvents
{
    /** Fields of the message that do not hold the event itself. */
    private const array ENVELOPE = ['eventId' => true, 'timestamp' => true, 'router' => true];

    private function __construct() {}

    /**
     * @param array<string, mixed> $message
     */
    public static function fromMessage(array $message): HistoryEvent
    {
        $type = array_key_first(array_diff_key($message, self::ENVELOPE)) ?? 'unknown';
        /** @var array{
         *     eventId: int,
         *     timestamp?: array{seconds: int, nanos: int},
         * } $message
         */
        $time = $message['timestamp'] ?? ['seconds' => 0, 'nanos' => 0];
        /** @var array{
         *     name?: string,
         *     input?: Text,
         *     result?: Text,
         *     taskScheduledId?: int,
         *     timerId?: int,
         *     failureDetails?: array{errorType: string, errorMessage: string},
         * } $event
         */
        $event = $message[$type] ?? [];

        $name = $event['name'] ?? '';

        return new HistoryEvent(
            $message['eventId'],
            $type,
            new \DateTimeImmutable('@' . $time['seconds'])->modify(
                '+' . intdiv($time['nanos'], 1000) . ' microseconds',
            ),
            $name === '' ? null : $name,
            $event['taskScheduledId'] ?? $event['timerId'] ?? null,
            array_key_exists('failureDetails', $event)
                ? "{$event['failureDetails']['errorType']}: {$event['failureDetails']['errorMessage']}"
                : null,
            $event['input']['value'] ?? null,
            $event['result']['value'] ?? null,
        );
    }
}
