<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Testing\ActivityCall;
use Dapr\Workflow\Internal\Worker\JsonPayload;
use Dapr\Workflow\Internal\Worker\WorkflowActionMapper;
use Dapr\Workflow\WorkflowStatus;
use LogicException;

/**
 * Carries out what a workflow asks for at the end of a turn, and records it in the history as the sidecar would.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per kind of action
final class WorkflowActions
{
    /** @var list<ActivityCall> */
    public private(set) array $activityCalls = [];

    public function __construct(
        private readonly TestedApp $app,
        private readonly TestedWorkflows $workflows,
        private readonly TestClock $clock,
    ) {}

    /**
     * @param array<string, mixed> $action a decoded `WorkflowAction`
     */
    public function carryOut(TestedWorkflow $workflow, array $action): void
    {
        /** @var int $id */
        $id = $action['id'];
        /** @var array{targetAppID?: string} $router */
        $router = $action['router'] ?? [];
        $appId = $router['targetAppID'] ?? $workflow->appId; // a task stays in the app of its workflow by default
        $type = array_find_key($action, static fn(mixed $_, string $key): bool => $key !== 'id' && $key !== 'router');
        /** @var array<string, mixed> $fields */
        $fields = $action[$type ?? ''] ?? [];
        match ($type) {
            'scheduleTask' => $this->callActivity($workflow, $id, $fields, $appId),
            'createTimer' => $this->createTimer($workflow, $id, $fields),
            'createChildWorkflow' => $this->startAnother(
                $workflow,
                $id,
                $fields,
                'childWorkflowInstanceCreated',
                $appId,
            ),
            'createDetachedWorkflow' => $this->startAnother(
                $workflow,
                $id,
                $fields,
                'detachedWorkflowInstanceCreated',
                $appId,
            ),
            'completeWorkflow' => $this->complete($workflow, $fields),
            default => throw new LogicException("The test engine does not know the action '{$type}'."),
        };
    }

    /**
     * @param array<array-key, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function recorded(int $id, string $event, array $fields): array
    {
        return ['eventId' => $id, 'timestamp' => $this->clock->timestamp(), $event => $fields];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function callActivity(TestedWorkflow $workflow, int $id, array $fields, ?string $appId): void
    {
        /** @var array{
         *     name: string,
         *     input?: array{value: string},
         *     taskExecutionId: string,
         *     historyPropagationScope?: int,
         * } $fields
         */
        $workflow->history[] = $this->recorded($id, 'taskScheduled', $fields);
        $this->activityCalls[] = new ActivityCall(
            $fields['name'],
            JsonPayload::decode($fields['input']['value'] ?? null),
            $workflow->id,
            $appId,
        );
        $this->app->assertHasActivity($fields['name'], $appId);
        /** @var array{result?: array{value: string}, failureDetails?: array<string, mixed>} $answer */
        $answer = $this->app->runActivity($fields['name'], [
            ...array_diff_key($fields, ['historyPropagationScope' => true]),
            'propagatedHistory' => $workflow->share($fields['historyPropagationScope'] ?? 0),
            'taskId' => $id,
            'workflowInstance' => ['instanceId' => $workflow->id],
        ]);
        $workflow->inbox[] = self::outcome('task', $id, $answer['result'] ?? null, $answer['failureDetails'] ?? null);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function createTimer(TestedWorkflow $workflow, int $id, array $fields): void
    {
        /** @var array{fireAt: array{seconds: int, nanos: int}, ...} $fields */
        $workflow->history[] = $this->recorded($id, 'timerCreated', $fields);
        $this->clock->schedule(TestClock::fromTimestamp($fields['fireAt']), $workflow, [
            'eventId' => -1,
            'timerFired' => ['fireAt' => $fields['fireAt'], 'timerId' => $id],
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function startAnother(TestedWorkflow $workflow, int $id, array $fields, string $event, ?string $appId): void
    {
        /** @var array{
         *     instanceId: string,
         *     name: string,
         *     input?: array{value: string},
         *     scheduledStartTimestamp?: array{seconds: int, nanos: int},
         *     historyPropagationScope?: int,
         * } $fields
         */
        $isChild = $event === 'childWorkflowInstanceCreated';
        $workflow->history[] = $this->recorded($id, $event, [
            'instanceId' => $fields['instanceId'],
            ...($isChild ? ['name' => $fields['name'], 'input' => $fields['input'] ?? null] : []),
        ]);
        $this->app->assertHasWorkflow($fields['name'], $appId);
        if ($this->workflows->isActive($fields['instanceId'], $appId)) {
            // Dapr only logs that it dropped the start of an independent workflow
            if ($isChild) {
                $workflow->inbox[] = self::outcome('childWorkflowInstance', $id, null, [
                    'errorType' => 'WorkflowInstanceAlreadyExists',
                    'errorMessage' => "an active workflow with ID '{$fields['instanceId']}' already exists",
                ]);
            }

            return;
        }
        $started = $this->workflows->start(
            $fields['name'],
            $fields['input'] ?? null,
            $fields['instanceId'],
            $isChild ? $workflow : null,
            $id,
            $fields['scheduledStartTimestamp'] ?? null,
            $appId,
        );
        $started->propagatedHistory = $workflow->share($fields['historyPropagationScope'] ?? 0);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function complete(TestedWorkflow $workflow, array $fields): void
    {
        /** @var array{
         *     workflowStatus: int,
         *     result?: array{value: string},
         *     failureDetails?: array<string, mixed>,
         *     carryoverEvents: list<array<string, mixed>>,
         * } $fields
         */
        if ($fields['workflowStatus'] === WorkflowActionMapper::CONTINUED_AS_NEW) {
            $this->workflows->restart($workflow, $fields['result'] ?? null, $fields['carryoverEvents']);

            return;
        }
        $workflow->status = match ($fields['workflowStatus']) {
            WorkflowActionMapper::COMPLETED => WorkflowStatus::Completed,
            WorkflowActionMapper::TERMINATED => WorkflowStatus::Terminated,
            default => WorkflowStatus::Failed,
        };
        $workflow->result = $fields['result']['value'] ?? null;
        $workflow->failure = $fields['failureDetails'] ?? null;
        $parent = $workflow->parent();
        if ($parent !== null) {
            $parent->inbox[] = self::outcome(
                'childWorkflowInstance',
                $workflow->parentTaskId,
                $fields['result'] ?? null,
                $workflow->failure,
                hasFailed: $workflow->status !== WorkflowStatus::Completed,
            );
        }
    }

    /**
     * @param array{value: string}|null $result
     * @param array<string, mixed>|null $failure
     *
     * @return array<string, mixed>
     */
    private static function outcome(
        string $kind,
        int $id,
        ?array $result,
        ?array $failure,
        bool $hasFailed = false,
    ): array {
        return [
            'eventId' => -1,
            ...(
                $failure !== null || $hasFailed
                    ? ["{$kind}Failed" => ['taskScheduledId' => $id, 'failureDetails' => $failure]]
                    : ["{$kind}Completed" => ['taskScheduledId' => $id, 'result' => $result]]
            ),
        ];
    }
}
