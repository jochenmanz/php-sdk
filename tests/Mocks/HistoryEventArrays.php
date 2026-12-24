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
use Dapr\Workflow\Internal\History\IndependentWorkflowStarted;
use Dapr\Workflow\Internal\History\TaskScheduled;
use Dapr\Workflow\Internal\History\TimerCreated;
use Dapr\Workflow\Internal\History\Unrecognized;
use Dapr\Workflow\Internal\History\WorkflowStarted;

/**
 * Lets tests write a history as arrays. `type` is the sidecar's name of the event; the other keys are those that
 * {@see self::data()} reads, and an optional `timestamp`. Any other type becomes `Unrecognized`.
 */
// @mago-expect lint:cyclomatic-complexity — one arm per history event type
final class HistoryEventArrays
{
    /**
     * @param array<string, mixed> $event
     */
    public static function read(array $event): HistoryEvent
    {
        return new HistoryEvent(self::data($event), $event['timestamp'] ?? null);
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function data(array $event): HistoryEventData
    {
        $name = $event['name'] ?? '';

        return match ($event['type']) {
            'workflowStarted' => new WorkflowStarted(),
            'executionStarted' => new ExecutionStarted($name, $event['input'] ?? null, $event['scheduledTime'] ?? null),
            'executionTerminated' => new ExecutionTerminated($event['output'] ?? null),
            'executionSuspended' => new ExecutionSuspended(),
            'executionResumed' => new ExecutionResumed(),
            'taskScheduled' => new TaskScheduled($event['taskId'], $name, $event['taskExecutionId'] ?? ''),
            'childWorkflowInstanceCreated' => new ChildWorkflowCreated($event['taskId'], $name),
            'detachedWorkflowInstanceCreated' => new IndependentWorkflowStarted($event['taskId'], $event['instanceId']),
            'timerCreated' => new TimerCreated($event['taskId'], $event['origin'] ?? ''),
            'taskCompleted', 'childWorkflowInstanceCompleted', 'timerFired' => new Completed($event['taskId'], $event['result'] ?? null),
            'taskFailed', 'childWorkflowInstanceFailed' => new Failed($event['taskId'], new FailureDetails(...$event['failureDetails'])),
            'eventRaised' => new EventRaised($event['eventName'], $event['data'] ?? null),
            default => new Unrecognized($event['type']),
        };
    }
}
