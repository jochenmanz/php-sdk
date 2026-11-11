<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Workflow\Proto;
use Google\Protobuf\StringValue;
use Google\Protobuf\Timestamp;

/**
 * Turns one action of `OrchestrationResult` into the `WorkflowAction` that goes to the sidecar.
 *
 * The executor builds its actions as loose arrays. This is the only place that reads their keys, and
 * it checks each value's type, so a malformed action fails with a clear message instead of reaching
 * the protobuf setters.
 */
final class WorkflowActionMapper
{
    /**
     * @param int $id The sequence ID of the action: its key in `OrchestrationResult::$actions`
     * @param array<array-key, mixed> $action
     * @throws \InvalidArgumentException When the action has an unknown type, or a value of the wrong type
     */
    public static function map(int $id, array $action): Proto\WorkflowAction
    {
        $protoAction = new Proto\WorkflowAction()->setId($id);
        $type = self::string($action, 'type');

        return match ($type) {
            'scheduleTask' => $protoAction->setScheduleTask(
                new Proto\ScheduleTaskAction()
                    ->setName(self::string($action, 'name'))
                    ->setInput(JsonPayload::encode($action['input'] ?? null))
                    ->setTaskExecutionId(self::string($action, 'taskExecutionId')),
            ),
            'createChildWorkflow' => $protoAction->setCreateChildWorkflow(
                new Proto\CreateChildWorkflowAction()
                    ->setInstanceId(self::string($action, 'instanceId'))
                    ->setName(self::string($action, 'name'))
                    ->setInput(JsonPayload::encode($action['input'] ?? null))
                    ->setVersion(self::stringValue(self::optionalString($action, 'version')))
                    ->setRetryParentInstanceInfo(self::retryParentInstanceInfo($action)),
            ),
            'createTimer' => $protoAction->setCreateTimer(
                new Proto\CreateTimerAction()
                    ->setFireAt(self::timestamp(self::string($action, 'fireAt')))
                    ->setCreateTimer(new Proto\TimerOriginCreateTimer()),
            ),
            'createEventTimeout' => $protoAction->setCreateTimer(
                new Proto\CreateTimerAction()
                    ->setFireAt(self::timestamp(self::string($action, 'fireAt')))
                    ->setExternalEvent(new Proto\TimerOriginExternalEvent()->setName(self::string(
                        $action,
                        'eventName',
                    ))),
            ),
            'createRetryTimer' => $protoAction->setCreateTimer(self::retryTimer($action)),
            'completeOrchestration' => $protoAction->setCompleteWorkflow(
                new Proto\CompleteWorkflowAction()
                    ->setWorkflowStatus(self::workflowStatus(self::optionalString($action, 'status') ?? 'completed'))
                    ->setResult(JsonPayload::encode($action['result'] ?? null)),
            ),
            default => throw new \InvalidArgumentException("Unknown action type '{$type}'"),
        };
    }

    /**
     * Retry attempts 2 and later of a child workflow link back to the first attempt's instance.
     * The action of the first attempt, or of a call without a policy, has no such key.
     *
     * @param array<array-key, mixed> $createChildWorkflow
     */
    private static function retryParentInstanceInfo(array $createChildWorkflow): ?Proto\RetryParentInstanceInfo
    {
        if (!array_key_exists('retryParentInstanceId', $createChildWorkflow)) {
            return null;
        }

        return new Proto\RetryParentInstanceInfo()->setInstanceID(self::string(
            $createChildWorkflow,
            'retryParentInstanceId',
        ));
    }

    /**
     * The timer of a retry chain: `activityRetry` carries the task execution ID, `childWorkflowRetry`
     * the first attempt's instance ID.
     *
     * @param array<array-key, mixed> $createRetryTimer
     */
    private static function retryTimer(array $createRetryTimer): Proto\CreateTimerAction
    {
        $timer = new Proto\CreateTimerAction()
            ->setFireAt(self::timestamp(self::string($createRetryTimer, 'fireAt')))
            ->setName(self::string($createRetryTimer, 'name'));
        $origin = self::string($createRetryTimer, 'origin');

        return match ($origin) {
            'activityRetry'
                => $timer->setActivityRetry(new Proto\TimerOriginActivityRetry()->setTaskExecutionId(self::string(
                $createRetryTimer,
                'taskExecutionId',
            ))),
            'childWorkflowRetry'
                => $timer->setChildWorkflowRetry(new Proto\TimerOriginChildWorkflowRetry()->setInstanceId(self::string(
                $createRetryTimer,
                'instanceId',
            ))),
            default => throw new \InvalidArgumentException("Unknown retry timer origin '{$origin}'"),
        };
    }

    private static function timestamp(string $time): Timestamp
    {
        $timestamp = new Timestamp();
        $timestamp->fromDateTime(new \DateTime($time));

        return $timestamp;
    }

    private static function stringValue(?string $value): ?StringValue
    {
        return $value !== null ? new StringValue()->setValue($value) : null;
    }

    private static function workflowStatus(string $status): int
    {
        return match ($status) {
            'completed' => Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED,
            'failed' => Proto\OrchestrationStatus::ORCHESTRATION_STATUS_FAILED,
            'terminated' => Proto\OrchestrationStatus::ORCHESTRATION_STATUS_TERMINATED,
            'continued_as_new' => Proto\OrchestrationStatus::ORCHESTRATION_STATUS_CONTINUED_AS_NEW,
            default => throw new \InvalidArgumentException("Unknown workflow status '{$status}'"),
        };
    }

    /**
     * @param array<array-key, mixed> $action
     */
    private static function string(array $action, string $key): string
    {
        return (
            self::optionalString($action, $key) ?? throw new \InvalidArgumentException(
                "Action field '{$key}' must be a string, but it is missing or null.",
            )
        );
    }

    /**
     * @param array<array-key, mixed> $action
     */
    private static function optionalString(array $action, string $key): ?string
    {
        if (!array_key_exists($key, $action) || $action[$key] === null) {
            return null;
        }

        return is_string($action[$key])
            ? $action[$key]
            : throw new \InvalidArgumentException(
                "Action field '{$key}' must be a string, but it is " . get_debug_type($action[$key]) . '.',
            );
    }
}
