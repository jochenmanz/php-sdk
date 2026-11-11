<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Workflow\Proto;
use Google\Protobuf\Timestamp;

/**
 * Reads a sidecar history event once and returns the array format `OrchestrationExecutor` replays.
 *
 * Every event has `type`, `eventId` and `timestamp`. Events that carry a sequence ID add `taskId`:
 * the event ID for scheduled and created events, the referenced scheduled ID for completions.
 * Each event type adds its own fields below. An event of an unknown type keeps only the common ones.
 *
 * A known type whose payload is missing throws `InvalidSidecarMessageException`: the oneof case
 * and its message are set together, so the sidecar never sends that.
 *
 * @psalm-import-type JsonValue from JsonPayload
 * @psalm-type HistoryEventArray = array{type: string, eventId: int, timestamp: ?\DateTimeImmutable, name?: string, input?: JsonValue, ...}
 * @psalm-type FailureDetailsArray = array{errorType: string, errorMessage: string, stackTrace: ?string, isNonRetriable: bool, innerFailure: ?array<array-key, mixed>}
 */
final class HistoryEventMapper
{
    /**
     * @return HistoryEventArray
     * @throws InvalidSidecarMessageException When the payload that the event type names is missing
     */
    public static function map(Proto\HistoryEvent $event): array
    {
        $type = $event->getEventType();
        // DateTimeImmutable preserves protobuf timestamps at microsecond precision.
        $common = [
            'type' => $type,
            'eventId' => $event->getEventId(),
            'timestamp' => self::dateTime($event->getTimestamp()),
        ];

        return match ($type) {
            'executionStarted' => [
                ...$common,
                ...self::executionStarted(self::payload($event->getExecutionStarted(), $type)),
            ],
            'executionTerminated' => [
                ...$common,
                'output' => JsonPayload::decode(
                    self::payload($event->getExecutionTerminated(), $type)->getInputUnwrapped(),
                ),
            ],
            'taskScheduled' => [
                ...$common,
                ...self::taskScheduled($event->getEventId(), self::payload($event->getTaskScheduled(), $type)),
            ],
            'taskCompleted' => [...$common, ...self::completion(self::payload($event->getTaskCompleted(), $type))],
            'taskFailed' => [...$common, ...self::failure(self::payload($event->getTaskFailed(), $type))],
            'childWorkflowInstanceCreated' => [
                ...$common,
                ...self::childWorkflowInstanceCreated($event->getEventId(), self::payload(
                    $event->getChildWorkflowInstanceCreated(),
                    $type,
                )),
            ],
            'childWorkflowInstanceCompleted' => [
                ...$common,
                ...self::completion(self::payload($event->getChildWorkflowInstanceCompleted(), $type)),
            ],
            'childWorkflowInstanceFailed' => [
                ...$common,
                ...self::failure(self::payload($event->getChildWorkflowInstanceFailed(), $type)),
            ],
            'timerCreated' => [...$common, 'taskId' => $event->getEventId()],
            'timerFired' => [...$common, 'taskId' => self::payload($event->getTimerFired(), $type)->getTimerId()],
            'eventRaised' => [...$common, ...self::eventRaised(self::payload($event->getEventRaised(), $type))],
            default => $common,
        };
    }

    /**
     * The failure of a `taskFailed` or `childWorkflowInstanceFailed` event. Absent details keep the
     * generic activity failure.
     *
     * @return FailureDetailsArray
     */
    public static function failureDetails(?Proto\TaskFailureDetails $details): array
    {
        if ($details === null) {
            return [
                'errorType' => 'ActivityFailed',
                'errorMessage' => 'Activity failed',
                'stackTrace' => null,
                'isNonRetriable' => false,
                'innerFailure' => null,
            ];
        }

        $inner = $details->getInnerFailure();

        return [
            'errorType' => $details->getErrorType(),
            'errorMessage' => $details->getErrorMessage(),
            'stackTrace' => $details->getStackTraceUnwrapped(),
            'isNonRetriable' => $details->getIsNonRetriable(),
            'innerFailure' => $inner !== null ? self::failureDetails($inner) : null,
        ];
    }

    /**
     * @return array{name: string, input: JsonValue, scheduledTime: ?\DateTimeImmutable}
     */
    private static function executionStarted(Proto\ExecutionStartedEvent $started): array
    {
        return [
            'name' => $started->getName(),
            'input' => JsonPayload::decode($started->getInputUnwrapped()),
            'scheduledTime' => self::dateTime($started->getScheduledStartTimestamp()),
        ];
    }

    /**
     * @return array{taskId: int, name: string, taskExecutionId: string}
     */
    private static function taskScheduled(int $eventId, Proto\TaskScheduledEvent $scheduled): array
    {
        return [
            'taskId' => $eventId,
            'name' => $scheduled->getName(),
            'taskExecutionId' => $scheduled->getTaskExecutionId(),
        ];
    }

    /**
     * @return array{taskId: int, instanceId: string, name: string}
     */
    private static function childWorkflowInstanceCreated(
        int $eventId,
        Proto\ChildWorkflowInstanceCreatedEvent $created,
    ): array {
        return [
            'taskId' => $eventId,
            'instanceId' => $created->getInstanceId(),
            'name' => $created->getName(),
        ];
    }

    /**
     * @return array{taskId: int, result: JsonValue}
     */
    private static function completion(Proto\TaskCompletedEvent|Proto\ChildWorkflowInstanceCompletedEvent $completed): array
    {
        return [
            'taskId' => $completed->getTaskScheduledId(),
            'result' => JsonPayload::decode($completed->getResultUnwrapped()),
        ];
    }

    /**
     * @return array{taskId: int, failureDetails: FailureDetailsArray}
     */
    private static function failure(Proto\TaskFailedEvent|Proto\ChildWorkflowInstanceFailedEvent $failed): array
    {
        return [
            'taskId' => $failed->getTaskScheduledId(),
            'failureDetails' => self::failureDetails($failed->getFailureDetails()),
        ];
    }

    /**
     * @return array{eventName: string, data: JsonValue}
     */
    private static function eventRaised(Proto\EventRaisedEvent $raised): array
    {
        return [
            'eventName' => $raised->getName(),
            'data' => JsonPayload::decode($raised->getInputUnwrapped()),
        ];
    }

    /**
     * @template T of object
     * @param T|null $payload The event's getter for the payload that its type names
     * @return T
     * @throws InvalidSidecarMessageException
     */
    private static function payload(?object $payload, string $type): object
    {
        return $payload ?? throw new InvalidSidecarMessageException("History event '{$type}' has no payload.");
    }

    private static function dateTime(?Timestamp $timestamp): ?\DateTimeImmutable
    {
        return $timestamp !== null ? \DateTimeImmutable::createFromInterface($timestamp->toDateTime()) : null;
    }
}
