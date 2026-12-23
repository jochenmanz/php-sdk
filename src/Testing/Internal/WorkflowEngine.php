<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Closure;
use Dapr\Grpc\Internal\Codec;
use Dapr\Testing\ActivityCall;
use Dapr\Workflow\Runtime\JsonPayload;
use Dapr\Workflow\Runtime\LocalExecutor;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\WorkflowStatus;
use LogicException;
use Psr\Log\NullLogger;

/**
 * Plays the sidecar for the workflow engine of the SDK: keeps the histories, and carries out what the workflows ask for.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per kind of action
// @mago-expect lint:kan-defect — follows from cyclomatic complexity
// @mago-expect lint:too-many-methods — one method per kind of action
final class WorkflowEngine
{
    /** Turns that workflows may take without waiting for a timer or an event. */
    private const int MOST_TURNS = 10_000;

    /** @var array<string, TestedWorkflow> by instance ID */
    public private(set) array $workflows = [];

    /** @var list<ActivityCall> */
    public private(set) array $activityCalls = [];

    private readonly Codec $codec;

    /** @var array<string, Closure> */
    private array $fakeActivities = [];

    /** @var array<string, Closure> */
    private array $fakeWorkflows = [];

    public function __construct(
        private Registry $registry,
        private readonly TestClock $clock,
    ) {
        $this->codec = new Codec();
    }

    public function fakeActivity(string $name, Closure $activity): void
    {
        $this->fakeActivities[$name] = $activity;
    }

    public function fakeWorkflow(string $name, Closure $workflow): void
    {
        $this->fakeWorkflows[$name] = $workflow;
    }

    public function deploy(Registry $registry): void
    {
        $this->registry = $registry;
        foreach ($this->workflows as $workflow) {
            $workflow->isStalled = false;
        }
    }

    /**
     * @param array{value: string}|null $input
     * @param array{seconds: int, nanos: int}|null $startAt
     */
    // @mago-expect lint:excessive-parameter-list — what the protocol says about a new instance
    public function start(
        string $name,
        ?array $input,
        ?string $instanceId = null,
        ?TestedWorkflow $parent = null,
        int $parentTaskId = 0,
        ?array $startAt = null,
    ): TestedWorkflow {
        $id = $instanceId ?? 'workflow-' . (count($this->workflows) + 1);
        $existing = $this->workflows[$id] ?? null;
        if ($existing !== null && !$existing->status->isTerminal()) {
            throw new LogicException("A workflow with the instance ID '{$id}' is running already.");
        }
        $workflow = new TestedWorkflow($id, $name, $parent, $parentTaskId);
        $this->workflows[$id] = $workflow;
        $started = TestedWorkflow::started($name, $input);
        if ($startAt === null) {
            $workflow->inbox[] = $started;
        } else {
            $this->clock->schedule(TestClock::fromTimestamp($startAt), $workflow, $started);
        }

        return $workflow;
    }

    /**
     * @param array<string, mixed> $event
     */
    public function deliver(TestedWorkflow $workflow, array $event): void
    {
        $workflow->inbox[] = $event;
        if (!array_key_exists('executionTerminated', $event)) {
            return;
        }
        foreach ($this->workflows as $child) {
            if ($child->parent === $workflow && !$child->status->isTerminal()) {
                $this->deliver($child, $event);
            }
        }
    }

    /**
     * Runs all workflows until each one waits for a later timer or an event, or has ended.
     */
    public function run(): void
    {
        for ($turns = 0; $turns < self::MOST_TURNS; $turns++) {
            $ready = array_find($this->workflows, static fn(TestedWorkflow $workflow): bool => $workflow->isReady());
            if ($ready !== null) {
                $this->turn($ready);
                continue;
            }
            if (!$this->clock->deliverNext($this->clock->now)) {
                return;
            }
        }
        throw new LogicException(
            'The workflows keep running without waiting for anything. Is one of them an endless loop?',
        );
    }

    private function turn(TestedWorkflow $workflow): void
    {
        $event = array_shift($workflow->inbox);
        if ($event === null) {
            return;
        }
        $turn = ['eventId' => -1, 'timestamp' => $this->clock->timestamp(), 'workflowStarted' => []];
        $fake = $this->fakeWorkflows[$workflow->name] ?? null;
        /** @var array{
         *     actions: list<array<string, mixed>>,
         *     customStatus?: array{value: string},
         *     version?: array{name?: string, patches: list<string>},
         * } $answer
         */
        $answer = $this->execute(
            $fake === null ? $this->registry : new Registry()->workflow($workflow->name, $fake),
            [
                'workflowRequest' => [
                    'instanceId' => $workflow->id,
                    'executionId' => ['value' => "{$workflow->id}-{$workflow->generation}"],
                    'pastEvents' => $workflow->history,
                    'newEvents' => [$turn, $event],
                ],
            ],
            'WorkflowResponse',
        );

        $known = $workflow->patches();
        $patches = $answer['version']['patches'] ?? [];
        $isMissing = array_key_exists('workflowVersionNotAvailable', $answer['actions'][0] ?? []);
        if ($isMissing || array_diff_assoc($known, $patches) !== []) {
            array_unshift($workflow->inbox, $event);
            $workflow->isStalled = true;

            return;
        }
        $turn['workflowStarted'] = ['version' => [
            'name' => $answer['version']['name'] ?? null,
            'patches' => array_slice($patches, count($known)),
        ]];
        $workflow->history = [...$workflow->history, $turn, $event];
        $workflow->customStatus = $answer['customStatus']['value'] ?? null;
        $workflow->status = match (true) {
            array_key_exists('executionResumed', $event) => WorkflowStatus::RUNNING,
            array_key_exists('executionSuspended', $event),
            $workflow->status === WorkflowStatus::SUSPENDED,
                => WorkflowStatus::SUSPENDED,
            default => WorkflowStatus::RUNNING,
        };
        foreach ($answer['actions'] as $action) {
            $this->carryOut($workflow, $action);
        }
    }

    /**
     * @param array<string, mixed> $action a decoded `WorkflowAction`
     */
    private function carryOut(TestedWorkflow $workflow, array $action): void
    {
        /** @var int $id */
        $id = $action['id'];
        /** @var array{targetAppID?: string} $router */
        $router = $action['router'] ?? [];
        $type = array_find_key($action, static fn(mixed $_, string $key): bool => $key !== 'id' && $key !== 'router');
        /** @var array<string, mixed> $fields */
        $fields = $action[$type ?? ''] ?? [];
        match ($type) {
            'scheduleTask' => $this->callActivity($workflow, $id, $fields, $router['targetAppID'] ?? null),
            'createTimer' => $this->createTimer($workflow, $id, $fields),
            'createChildWorkflow' => $this->startAnother($workflow, $id, $fields, 'childWorkflowInstanceCreated'),
            'createDetachedWorkflow' => $this->startAnother($workflow, $id, $fields, 'detachedWorkflowInstanceCreated'),
            'completeWorkflow' => $this->complete($workflow, $fields),
            default => throw new LogicException("The test engine does not know the action '{$type}'."),
        };
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function callActivity(TestedWorkflow $workflow, int $id, array $fields, ?string $appId): void
    {
        /** @var array{name: string, input?: array{value: string}, taskExecutionId: string} $fields */
        $workflow->history[] = ['eventId' => $id, 'taskScheduled' => $fields];
        $this->activityCalls[] = new ActivityCall(
            $fields['name'],
            JsonPayload::decode($fields['input']['value'] ?? null),
            $workflow->id,
            $appId,
        );
        $fake = $this->fakeActivities[$fields['name']] ?? null;
        /** @var array{result?: array{value: string}, failureDetails?: array<string, mixed>} $answer */
        $answer = $this->execute(
            $fake === null ? $this->registry : new Registry()->activity($fields['name'], $fake),
            [
                'activityRequest' => [
                    ...$fields,
                    'taskId' => $id,
                    'workflowInstance' => ['instanceId' => $workflow->id],
                ],
            ],
            'ActivityResponse',
        );
        $workflow->inbox[] = self::outcome('task', $id, $answer['result'] ?? null, $answer['failureDetails'] ?? null);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function createTimer(TestedWorkflow $workflow, int $id, array $fields): void
    {
        /** @var array{fireAt: array{seconds: int, nanos: int}, ...} $fields */
        $workflow->history[] = ['eventId' => $id, 'timerCreated' => $fields];
        $this->clock->schedule(TestClock::fromTimestamp($fields['fireAt']), $workflow, [
            'eventId' => -1,
            'timerFired' => ['fireAt' => $fields['fireAt'], 'timerId' => $id],
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function startAnother(TestedWorkflow $workflow, int $id, array $fields, string $event): void
    {
        /** @var array{
         *     instanceId: string,
         *     name: string,
         *     input?: array{value: string},
         *     scheduledStartTimestamp?: array{seconds: int, nanos: int},
         * } $fields
         */
        $isChild = $event === 'childWorkflowInstanceCreated';
        $workflow->history[] = [
            'eventId' => $id,
            $event => [
                'instanceId' => $fields['instanceId'],
                ...($isChild ? ['name' => $fields['name']] : []),
            ],
        ];
        $this->start(
            $fields['name'],
            $fields['input'] ?? null,
            $fields['instanceId'],
            $isChild ? $workflow : null,
            $id,
            $fields['scheduledStartTimestamp'] ?? null,
        );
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
        // The numbers of `OrchestrationStatus` in the protocol
        $status = match ($fields['workflowStatus']) {
            1 => WorkflowStatus::COMPLETED,
            2 => WorkflowStatus::CONTINUED_AS_NEW,
            5 => WorkflowStatus::TERMINATED,
            default => WorkflowStatus::FAILED,
        };
        if ($status === WorkflowStatus::CONTINUED_AS_NEW) {
            $workflow->inbox = [...$fields['carryoverEvents'], ...$workflow->inbox];
            $workflow->restart($fields['result'] ?? null);

            return;
        }
        $workflow->status = $status;
        $workflow->result = $fields['result']['value'] ?? null;
        $workflow->failure = $fields['failureDetails'] ?? null;
        if ($workflow->parent !== null) {
            $workflow->parent->inbox[] = self::outcome(
                'childWorkflowInstance',
                $workflow->parentTaskId,
                $fields['result'] ?? null,
                $workflow->failure,
                hasFailed: $status !== WorkflowStatus::COMPLETED,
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

    /**
     * Sends a work item through the engine as the bytes that a worker would receive.
     *
     * @param array<string, mixed> $workItem
     *
     * @return array<string, mixed>
     */
    private function execute(Registry $registry, array $workItem, string $answer): array
    {
        $result = new LocalExecutor($registry, new NullLogger())->execute($this->codec->encode('WorkItem', $workItem));

        return $this->codec->decode($answer, (string) $result?->message);
    }
}
