<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

use Dapr\Workflow\Internal\Action\PostponeContinueAsNew;
use Dapr\Workflow\Internal\Worker\FailureDetailsMapper;
use Dapr\Workflow\Internal\Worker\JsonPayload;
use Dapr\Workflow\Internal\Worker\WorkflowVersion;

/**
 * Maps a sidecar `HistoryEvent` message to the `HistoryEvent` consumed by `OrchestrationExecutor`.
 *
 * Scheduled/created events use the event ID as their sequence ID; completions reference the sequence ID
 * they resolve. Unknown event types map to `Unrecognized` so newer sidecars remain forward-compatible.
 *
 * @phpstan-type Text array{value: string}
 * @phpstan-type Completion array{taskScheduledId: int, result?: Text}
 * @phpstan-type Failure array{taskScheduledId: int, failureDetails?: array<string, mixed>}
 * @phpstan-type Time array{seconds: int, nanos: int}
 *
 * @internal
 */
final class HistoryEventMapper
{
    /** The fields of the message that hold the event itself; at most one of them is set. */
    private const array TYPES = [
        'workflowStarted' => true,
        'executionStarted' => true,
        'executionTerminated' => true,
        'executionSuspended' => true,
        'executionResumed' => true,
        'taskScheduled' => true,
        'taskCompleted' => true,
        'taskFailed' => true,
        'timerCreated' => true,
        'timerFired' => true,
        'childWorkflowInstanceCreated' => true,
        'childWorkflowInstanceCompleted' => true,
        'childWorkflowInstanceFailed' => true,
        'detachedWorkflowInstanceCreated' => true,
        'eventRaised' => true,
    ];

    /** @param array<string, mixed> $event */
    private static function timerOrigin(array $event): string
    {
        /** @var array{name: string}|null $external */
        $external = $event['externalEvent'] ?? null;
        return match (true) {
            ($event['name'] ?? null) === PostponeContinueAsNew::NAME => PostponeContinueAsNew::NAME,
            $external !== null => 'externalEvent:' . EventRaised::key($external['name']),
            array_key_exists('activityRetry', $event) => 'activityRetry',
            array_key_exists('childWorkflowRetry', $event) => 'childWorkflowRetry',
            array_key_exists('createTimer', $event) => 'createTimer',
            default => '', // Older histories lack origin information.
        };
    }

    private function __construct() {}

    /**
     * @param array<string, mixed> $message
     */
    public static function map(array $message): HistoryEvent
    {
        /** @var int $eventId */
        $eventId = $message['eventId'];
        /** @var Time|null $timestamp */
        $timestamp = $message['timestamp'] ?? null;
        $type = (string) array_key_first(array_intersect_key($message, self::TYPES));
        /** @var array<string, mixed> $event */
        $event = $message[$type] ?? [];

        return new HistoryEvent(self::data($type, $eventId, $event), self::dateTime($timestamp));
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function data(string $type, int $eventId, array $event): HistoryEventData
    {
        // The codec validated each field against the protobuf schema.
        return match ($type) {
            'workflowStarted' => new WorkflowStarted(WorkflowVersion::recordedIn([[
                'workflowStarted' => $event,
            ]])->patches),
            'executionStarted' => self::started($event),
            'executionTerminated' => new ExecutionTerminated(self::payload($event, 'input')),
            'executionSuspended' => new ExecutionSuspended(),
            'executionResumed' => new ExecutionResumed(),
            'taskScheduled' => self::scheduled($eventId, $event),
            'timerCreated' => new TimerCreated($eventId, self::timerOrigin($event)),
            'timerFired' => new Completed((int) $event['timerId']),
            'childWorkflowInstanceCreated' => new ChildWorkflowCreated($eventId, (string) $event['name']),
            'detachedWorkflowInstanceCreated' => new IndependentWorkflowStarted(
                $eventId,
                (string) $event['instanceId'],
            ),
            'taskCompleted',
            'childWorkflowInstanceCompleted',
                => new Completed((int) $event['taskScheduledId'], self::payload($event, 'result')),
            'taskFailed', 'childWorkflowInstanceFailed' => self::failed($event),
            'eventRaised' => new EventRaised((string) $event['name'], self::payload($event, 'input')),
            default => new Unrecognized('unknown'),
        };
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function started(array $event): ExecutionStarted
    {
        /** @var Time|null $scheduled */
        $scheduled = $event['scheduledStartTimestamp'] ?? null;

        return new ExecutionStarted(
            (string) $event['name'],
            self::payload($event, 'input'),
            self::dateTime($scheduled),
        );
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function scheduled(int $eventId, array $event): TaskScheduled
    {
        return new TaskScheduled($eventId, (string) $event['name'], (string) $event['taskExecutionId']);
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function failed(array $event): Failed
    {
        /** @var array<string, mixed>|null $details */
        $details = $event['failureDetails'] ?? null;

        return new Failed((int) $event['taskScheduledId'], FailureDetailsMapper::fromMessage($details));
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function payload(array $event, string $field): bool|int|float|string|array|null
    {
        /** @var Text|null $payload */
        $payload = $event[$field] ?? null;

        return JsonPayload::decode($payload['value'] ?? null);
    }

    /**
     * @param Time|null $time
     */
    private static function dateTime(?array $time): ?\DateTimeImmutable
    {
        if ($time === null) {
            return null;
        }
        // Truncate sub-microsecond precision, which DateTimeImmutable cannot represent.
        $microseconds = intdiv($time['nanos'], 1000);
        $second = \DateTimeImmutable::createFromTimestamp($time['seconds']);

        return $microseconds >= 0 && $microseconds < 1_000_000
            ? $second->setMicrosecond($microseconds)
            : $second->modify("{$microseconds} microseconds"); // not valid, but no reason to stop the worker
    }
}
