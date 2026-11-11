<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\Action\CompleteOrchestration;
use Dapr\Workflow\Runtime\Action\ContinueAsNew;
use Dapr\Workflow\Runtime\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflow;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Runtime\Action\CreateEventTimeout;
use Dapr\Workflow\Runtime\Action\CreateTimer;
use Dapr\Workflow\Runtime\Action\FailOrchestration;
use Dapr\Workflow\Runtime\Action\OrchestrationAction;
use Dapr\Workflow\Runtime\Action\ScheduleTask;
use Dapr\Workflow\Runtime\Action\TerminateOrchestration;
use Google\Protobuf\StringValue;
use Google\Protobuf\Timestamp;

/**
 * Turns one `OrchestrationAction` into the `WorkflowAction` that goes to the sidecar. Every action the worker
 * reports, the failure and the continue-as-new of a workflow included, takes this one path.
 */
final class WorkflowActionMapper
{
    /**
     * @param int $id The sequence ID of the action: its key in `OrchestrationResult::$actions`
     * @throws \LogicException When the action is a variant this mapper does not know
     */
    public static function map(int $id, OrchestrationAction $action): Proto\WorkflowAction
    {
        $protoAction = new Proto\WorkflowAction()->setId($id);

        return match (true) {
            $action instanceof ScheduleTask => $protoAction->setScheduleTask(
                new Proto\ScheduleTaskAction()
                    ->setName($action->name)
                    ->setInput(JsonPayload::encode($action->input))
                    ->setTaskExecutionId($action->taskExecutionId),
            ),
            $action instanceof CreateChildWorkflow => $protoAction->setCreateChildWorkflow(self::childWorkflow(
                $action,
            )),
            $action instanceof CreateTimer,
            $action instanceof CreateEventTimeout,
            $action instanceof CreateActivityRetryTimer,
            $action instanceof CreateChildWorkflowRetryTimer,
                => $protoAction->setCreateTimer(self::timer($action)),
            $action instanceof CompleteOrchestration,
            $action instanceof TerminateOrchestration,
            $action instanceof ContinueAsNew,
            $action instanceof FailOrchestration,
                => $protoAction->setCompleteWorkflow(self::completion($action)),
            default => throw new \LogicException('No protocol mapping for ' . $action::class),
        };
    }

    private static function childWorkflow(CreateChildWorkflow $action): Proto\CreateChildWorkflowAction
    {
        return new Proto\CreateChildWorkflowAction()
            ->setInstanceId($action->instanceId)
            ->setName($action->name)
            ->setInput(JsonPayload::encode($action->input))
            ->setVersion($action->version !== null ? new StringValue()->setValue($action->version) : null)
            ->setRetryParentInstanceInfo(
                $action->retryParentInstanceId !== null
                    ? new Proto\RetryParentInstanceInfo()->setInstanceID($action->retryParentInstanceId)
                    : null,
            );
    }

    private static function timer(CreateTimer|CreateEventTimeout|CreateActivityRetryTimer|CreateChildWorkflowRetryTimer $action): Proto\CreateTimerAction
    {
        // Timers are sent with millisecond precision, as the executor has always formatted their deadline.
        $timer = new Proto\CreateTimerAction()->setFireAt(
            new Timestamp()
                ->setSeconds($action->fireAt->getTimestamp())
                ->setNanos((int) $action->fireAt->format('v') * 1_000_000),
        );

        return match (true) {
            $action instanceof CreateTimer => $timer->setCreateTimer(new Proto\TimerOriginCreateTimer()),
            $action instanceof CreateEventTimeout
                => $timer->setExternalEvent(new Proto\TimerOriginExternalEvent()->setName($action->eventName)),
            $action instanceof CreateActivityRetryTimer => $timer
                ->setName($action->name)
                ->setActivityRetry(new Proto\TimerOriginActivityRetry()->setTaskExecutionId($action->taskExecutionId)),
            $action instanceof CreateChildWorkflowRetryTimer => $timer
                ->setName($action->name)
                ->setChildWorkflowRetry(new Proto\TimerOriginChildWorkflowRetry()->setInstanceId($action->instanceId)),
        };
    }

    private static function completion(CompleteOrchestration|TerminateOrchestration|ContinueAsNew|FailOrchestration $action): Proto\CompleteWorkflowAction
    {
        return match (true) {
            $action instanceof CompleteOrchestration => self::completionWith(
                Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED,
                $action->result,
            ),
            $action instanceof TerminateOrchestration => self::completionWith(
                Proto\OrchestrationStatus::ORCHESTRATION_STATUS_TERMINATED,
                $action->output,
            ),
            $action instanceof ContinueAsNew => self::completionWith(
                Proto\OrchestrationStatus::ORCHESTRATION_STATUS_CONTINUED_AS_NEW,
                $action->newInput,
            ),
            $action instanceof FailOrchestration => new Proto\CompleteWorkflowAction()
                ->setWorkflowStatus(Proto\OrchestrationStatus::ORCHESTRATION_STATUS_FAILED)
                ->setFailureDetails(FailureDetailsMapper::map($action->failure)),
        };
    }

    private static function completionWith(int $status, mixed $result): Proto\CompleteWorkflowAction
    {
        return new Proto\CompleteWorkflowAction()
            ->setWorkflowStatus($status)
            ->setResult(JsonPayload::encode($result));
    }
}
