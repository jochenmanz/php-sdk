<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\History\ChildWorkflowCreated;
use Dapr\Workflow\Runtime\History\Completed;
use Dapr\Workflow\Runtime\History\EventRaised;
use Dapr\Workflow\Runtime\History\ExecutionResumed;
use Dapr\Workflow\Runtime\History\ExecutionStarted;
use Dapr\Workflow\Runtime\History\ExecutionSuspended;
use Dapr\Workflow\Runtime\History\ExecutionTerminated;
use Dapr\Workflow\Runtime\History\Failed;
use Dapr\Workflow\Runtime\History\HistoryEvent;
use Dapr\Workflow\Runtime\History\HistoryEventData;
use Dapr\Workflow\Runtime\History\TaskScheduled;
use Dapr\Workflow\Runtime\History\TimerCreated;
use Dapr\Workflow\Runtime\History\Unrecognized;
use Dapr\Workflow\Runtime\History\WorkflowStarted;
use Google\Protobuf\Timestamp;

/**
 * Reads a sidecar history event once and returns the `HistoryEvent` that `OrchestrationExecutor` replays.
 *
 * The scheduled and created events take the event ID as their sequence ID; a completion refers to the sequence ID
 * it completes. An event of an unknown type becomes `Unrecognized` and keeps only its timestamp.
 *
 * A known type whose payload is missing throws `InvalidSidecarMessageException`: the oneof case
 * and its message are set together, so the sidecar never sends that.
 */
final class HistoryEventMapper
{
    /**
     * @throws InvalidSidecarMessageException When the payload that the event type names is missing
     */
    public static function map(Proto\HistoryEvent $event): HistoryEvent
    {
        // DateTimeImmutable preserves protobuf timestamps at microsecond precision.
        return new HistoryEvent(self::data($event), self::dateTime($event->getTimestamp()));
    }

    /**
     * @throws InvalidSidecarMessageException
     */
    private static function data(Proto\HistoryEvent $event): HistoryEventData
    {
        $type = $event->getEventType();
        $eventId = $event->getEventId();

        return match ($type) {
            'workflowStarted' => new WorkflowStarted(),
            'executionStarted' => self::executionStarted(self::payload($event->getExecutionStarted(), $type)),
            'executionTerminated' => new ExecutionTerminated(
                JsonPayload::decode(self::payload($event->getExecutionTerminated(), $type)->getInputUnwrapped()),
            ),
            'executionSuspended' => new ExecutionSuspended(),
            'executionResumed' => new ExecutionResumed(),
            'taskScheduled' => self::taskScheduled($eventId, self::payload($event->getTaskScheduled(), $type)),
            'childWorkflowInstanceCreated' => new ChildWorkflowCreated(
                $eventId,
                self::payload($event->getChildWorkflowInstanceCreated(), $type)->getName(),
            ),
            'timerCreated' => new TimerCreated($eventId),
            'taskCompleted' => self::completed(self::payload($event->getTaskCompleted(), $type)),
            'childWorkflowInstanceCompleted' => self::completed(self::payload(
                $event->getChildWorkflowInstanceCompleted(),
                $type,
            )),
            'timerFired' => new Completed(self::payload($event->getTimerFired(), $type)->getTimerId()),
            'taskFailed' => self::failed(self::payload($event->getTaskFailed(), $type)),
            'childWorkflowInstanceFailed' => self::failed(self::payload(
                $event->getChildWorkflowInstanceFailed(),
                $type,
            )),
            'eventRaised' => self::eventRaised(self::payload($event->getEventRaised(), $type)),
            default => new Unrecognized($type),
        };
    }

    private static function executionStarted(Proto\ExecutionStartedEvent $started): ExecutionStarted
    {
        return new ExecutionStarted(
            name: $started->getName(),
            input: JsonPayload::decode($started->getInputUnwrapped()),
            scheduledTime: self::dateTime($started->getScheduledStartTimestamp()),
        );
    }

    private static function taskScheduled(int $eventId, Proto\TaskScheduledEvent $scheduled): TaskScheduled
    {
        return new TaskScheduled($eventId, $scheduled->getName(), $scheduled->getTaskExecutionId());
    }

    private static function completed(Proto\TaskCompletedEvent|Proto\ChildWorkflowInstanceCompletedEvent $completed): Completed
    {
        return new Completed($completed->getTaskScheduledId(), JsonPayload::decode($completed->getResultUnwrapped()));
    }

    private static function failed(Proto\TaskFailedEvent|Proto\ChildWorkflowInstanceFailedEvent $failed): Failed
    {
        return new Failed($failed->getTaskScheduledId(), self::failureDetails($failed->getFailureDetails()));
    }

    private static function eventRaised(Proto\EventRaisedEvent $raised): EventRaised
    {
        return new EventRaised($raised->getName(), JsonPayload::decode($raised->getInputUnwrapped()));
    }

    /**
     * The failure of a `taskFailed` or `childWorkflowInstanceFailed` event. Absent details keep the
     * generic activity failure.
     */
    private static function failureDetails(?Proto\TaskFailureDetails $details): FailureDetails
    {
        if ($details === null) {
            return FailureDetails::fromHistory([]);
        }

        $inner = $details->getInnerFailure();

        return new FailureDetails(
            errorType: $details->getErrorType(),
            errorMessage: $details->getErrorMessage(),
            stackTrace: $details->getStackTraceUnwrapped(),
            isNonRetriable: $details->getIsNonRetriable(),
            innerFailure: $inner !== null ? self::failureDetails($inner) : null,
        );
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
