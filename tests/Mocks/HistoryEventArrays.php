<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\History\ChildWorkflowCreated;
use Dapr\Workflow\Internal\History\Completed;
use Dapr\Workflow\Internal\History\EventRaised;
use Dapr\Workflow\Internal\History\ExecutionResumed;
use Dapr\Workflow\Internal\History\ExecutionStarted;
use Dapr\Workflow\Internal\History\ExecutionSuspended;
use Dapr\Workflow\Internal\History\ExecutionTerminated;
use Dapr\Workflow\Internal\History\Failed;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\History\HistoryEventData;
use Dapr\Workflow\Internal\History\TaskScheduled;
use Dapr\Workflow\Internal\History\TimerCreated;
use Dapr\Workflow\Internal\History\Unrecognized;
use Dapr\Workflow\Internal\History\WorkflowStarted;

/**
 * Reads the array history format that `OrchestrationExecutor::execute()` accepted before events were typed, so
 * callers that build history by hand keep working.
 *
 * An array has a `type` (the sidecar's event name) and an optional `timestamp`. Each type adds its fields:
 * - `executionStarted`: `name`, `input`, `scheduledTime` (a `DateTimeImmutable` or a date string)
 * - `executionTerminated`: `output`
 * - `taskScheduled`: `taskId`, `name`, `taskExecutionId`; `childWorkflowInstanceCreated`: `taskId`, `name`;
 *   `timerCreated`: `taskId`
 * - `taskCompleted`, `childWorkflowInstanceCompleted`, `timerFired`: `taskId`, `result`
 * - `taskFailed`, `childWorkflowInstanceFailed`: `taskId`, `failureDetails` (see `fromHistory()`)
 * - `eventRaised`: `eventName`, `data`
 *
 * Optional fields default as they always did. A field an event cannot work without (`taskId`, `eventName`) must be
 * present: its absence throws `\InvalidArgumentException` here instead of surfacing later in the replay. Any other
 * type, or none, becomes `Unrecognized`.
 */
// @mago-expect lint:cyclomatic-complexity — one arm per history event type, plus the checks of its fields
final class HistoryEventArrays
{
    /**
     * @param HistoryEvent|array<array-key, mixed> $event
     * @throws \InvalidArgumentException When a field that the event's type requires is missing or mistyped
     */
    public static function read(HistoryEvent|array $event): HistoryEvent
    {
        if ($event instanceof HistoryEvent) {
            return $event;
        }

        // @mago-expect analysis:mixed-assignment — hand-built history is untyped; narrowed with instanceof below
        $timestamp = $event['timestamp'] ?? null;

        return new HistoryEvent(self::data($event), $timestamp instanceof \DateTimeImmutable ? $timestamp : null);
    }

    /**
     * @param array<array-key, mixed> $event
     * @throws \InvalidArgumentException
     */
    private static function data(array $event): HistoryEventData
    {
        // @mago-expect analysis:mixed-assignment — hand-built history is untyped; narrowed to a string below
        $type = $event['type'] ?? '';
        $type = is_string($type) ? $type : '';

        return match ($type) {
            'workflowStarted' => new WorkflowStarted(),
            'executionStarted' => new ExecutionStarted(
                name: self::string($event, 'name'),
                input: $event['input'] ?? null,
                scheduledTime: self::time($event['scheduledTime'] ?? null),
            ),
            'executionTerminated' => new ExecutionTerminated($event['output'] ?? null),
            'executionSuspended' => new ExecutionSuspended(),
            'executionResumed' => new ExecutionResumed(),
            'taskScheduled' => new TaskScheduled(
                self::taskId($event, $type),
                self::string($event, 'name'),
                self::string($event, 'taskExecutionId'),
            ),
            'childWorkflowInstanceCreated' => new ChildWorkflowCreated(
                self::taskId($event, $type),
                self::string($event, 'name'),
            ),
            'detachedWorkflowInstanceCreated' => new \Dapr\Workflow\Internal\History\IndependentWorkflowStarted(
                self::taskId($event, $type),
                self::string($event, 'instanceId'),
            ),
            'timerCreated' => new TimerCreated(self::taskId($event, $type), self::string($event, 'origin')),
            'taskCompleted', 'childWorkflowInstanceCompleted', 'timerFired' => new Completed(
                self::taskId($event, $type),
                $event['result'] ?? null,
            ),
            'taskFailed', 'childWorkflowInstanceFailed' => new Failed(
                self::taskId($event, $type),
                self::fromHistory(self::details($event['failureDetails'] ?? null)),
            ),
            'eventRaised' => new EventRaised(self::eventName($event), $event['data'] ?? null),
            default => new Unrecognized($type),
        };
    }

    /**
     * @param array<array-key, mixed> $event
     * @throws \InvalidArgumentException
     */
    private static function taskId(array $event, string $type): int
    {
        // @mago-expect analysis:mixed-assignment — hand-built history is untyped; checked with is_int() below
        $taskId = $event['taskId'] ?? null;

        return is_int($taskId)
            ? $taskId
            : throw new \InvalidArgumentException("History event '{$type}' needs an integer 'taskId'.");
    }

    /**
     * @param array<array-key, mixed> $event
     * @throws \InvalidArgumentException
     */
    private static function eventName(array $event): string
    {
        // @mago-expect analysis:mixed-assignment — hand-built history is untyped; checked with is_string() below
        $name = $event['eventName'] ?? null;

        return is_string($name)
            ? $name
            : throw new \InvalidArgumentException("History event 'eventRaised' needs a string 'eventName'.");
    }

    /**
     * An optional text field; absent or empty values become an empty string.
     *
     * @param array<array-key, mixed> $event
     */
    private static function string(array $event, string $key): string
    {
        return (string) ($event[$key] ?? '');
    }

    /**
     * An unparseable date string is ignored so replay falls back to the turn timestamp.
     */
    private static function time(mixed $time): ?\DateTimeImmutable
    {
        if ($time instanceof \DateTimeImmutable) {
            return $time;
        }
        if (!is_string($time)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($time);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function details(mixed $details): array
    {
        return is_array($details) ? $details : [];
    }

    /**
     * Build the details from the `failureDetails` array of a `taskFailed` or `childWorkflowInstanceFailed`
     * history event. History without details keeps the generic activity failure.
     *
     * @param array<array-key, mixed> $details
     */
    private static function fromHistory(array $details): FailureDetails
    {
        return new FailureDetails(
            errorType: (string) ($details['errorType'] ?? 'ActivityFailed'),
            errorMessage: (string) ($details['errorMessage'] ?? 'Activity failed'),
            stackTrace: ($details['stackTrace'] ?? null) !== null ? (string) $details['stackTrace'] : null,
            // Preserve PHP's protocol-value coercion for this optional history field.
            // @mago-expect analysis:mixed-operand — History data is decoded dynamically; preserve its existing boolean cast.
            isNonRetriable: (bool) ($details['isNonRetriable'] ?? false),
            innerFailure: is_array($details['innerFailure'] ?? null)
                ? self::fromHistory($details['innerFailure'])
                : null,
        );
    }
}
