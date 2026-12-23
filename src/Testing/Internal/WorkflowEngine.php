<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Closure;
use Dapr\Grpc\Internal\Codec;
use Dapr\Testing\ActivityCall;
use Dapr\Workflow\Internal\Worker\JsonPayload;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowStatus;
use Generator;
use LogicException;
use Psr\Log\NullLogger;
use Throwable;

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
    /** Turns that one workflow may take before it has to end or continue as new. Each one replays the whole history. */
    private const int MOST_TURNS = 250;

    /** Turns that all workflows may take without waiting for a timer or an event. */
    private const int MOST_TURNS_AT_ONCE = 5_000;

    /** Value of `OrchestrationStatus`. */
    private const int CONTINUED_AS_NEW = 2;

    /** @var list<TestedWorkflow> every instance so far */
    public private(set) array $workflows = [];

    /** @var list<ActivityCall> */
    public private(set) array $activityCalls = [];

    private readonly Codec $codec;

    /** @var array<string, Closure> */
    private array $fakeActivities = [];

    /** @var array<string, Closure> */
    private array $fakeWorkflows = [];

    private int $executions = 0;

    private bool $isRunning = false;

    /** An assertion of the test that failed inside a fake. The workflow must not handle it like a failed activity. */
    private ?Throwable $failedAssertion = null;

    public function __construct(
        private Registry $registry,
        private readonly TestClock $clock,
    ) {
        $this->codec = new Codec();
    }

    public function fakeActivity(string $name, Closure $activity): void
    {
        $this->fakeActivities[$name] = $this->watched($activity);
    }

    public function fakeWorkflow(string $name, Closure $workflow): void
    {
        $this->fakeWorkflows[$name] = $this->watched($workflow);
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
        ?string $appId = null,
    ): TestedWorkflow {
        $id = $instanceId ?? $this->unusedId();
        if ($this->isActive($id, $appId)) {
            throw new LogicException("A workflow with the instance ID '{$id}' is running already.");
        }
        $workflow = new TestedWorkflow($id, $name, $this->nextExecutionId($id), $parent, $parentTaskId, $appId);
        $this->workflows[] = $workflow;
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
        // An event wakes a workflow whose start was scheduled for later.
        $start = $workflow->status === WorkflowStatus::PENDING ? $this->clock->withdraw($workflow) : [];
        $workflow->inbox = [...$workflow->inbox, ...$start, $event];
        if (!array_key_exists('executionTerminated', $event)) {
            return;
        }
        foreach ($this->workflows as $child) {
            if ($child->parent() === $workflow && !$child->status->isTerminal()) {
                $this->deliver($child, $event);
            }
        }
    }

    /**
     * Runs all workflows until each one waits for a later timer or an event, or has ended.
     */
    public function run(): void
    {
        if ($this->isRunning) {
            return; // called by a fake: the loop that runs it goes on with the event
        }
        $this->isRunning = true;
        try {
            $this->runAll();
        } finally {
            $this->isRunning = false;
        }
    }

    private function runAll(): void
    {
        for ($turns = 0; $turns < self::MOST_TURNS_AT_ONCE; $turns++) {
            $ready = array_find($this->workflows, static fn(TestedWorkflow $workflow): bool => $workflow->isReady());
            if ($ready === null && !$this->clock->deliverNext($this->clock->now)) {
                return;
            }
            if ($ready !== null) {
                $this->turn($ready);
            }
            $failure = $this->failedAssertion;
            $this->failedAssertion = null;
            if ($failure !== null) {
                throw $failure;
            }
        }
        throw new LogicException(
            'The workflows keep running without waiting for anything. Is one of them an endless loop?',
        );
    }

    /** Every app has instance IDs of its own. */
    private function isActive(string $id, ?string $appId): bool
    {
        return array_any(
            $this->workflows,
            static fn(TestedWorkflow $workflow): bool => (
                $workflow->id === $id
                && $workflow->appId === $appId
                && !$workflow->status->isTerminal()
            ),
        );
    }

    private function unusedId(): string
    {
        $used = array_map(static fn(TestedWorkflow $workflow): string => $workflow->id, $this->workflows);
        $number = count($used) + 1;
        while (in_array("workflow-{$number}", $used, true)) {
            $number++;
        }

        return "workflow-{$number}";
    }

    private function nextExecutionId(string $id): string
    {
        $this->executions++;

        return "{$id}-{$this->executions}";
    }

    private function watched(Closure $fake): Closure
    {
        return function (mixed ...$arguments) use ($fake): mixed {
            try {
                // @mago-expect analysis:mixed-assignment — a fake may return anything
                $result = $fake(...$arguments);
            } catch (Throwable $failure) {
                throw $this->noted($failure);
            }

            return $result instanceof Generator ? $this->watchedSteps($result) : $result;
        };
    }

    /**
     * The body of a generator runs only while the engine advances it.
     */
    private function watchedSteps(Generator $steps): Generator
    {
        try {
            return yield from $steps;
        } catch (Throwable $failure) {
            throw $this->noted($failure);
        }
    }

    private function noted(Throwable $failure): Throwable
    {
        if (is_a($failure, 'PHPUnit\\Framework\\AssertionFailedError')) {
            $this->failedAssertion ??= $failure;
        }

        return $failure;
    }

    private function turn(TestedWorkflow $workflow): void
    {
        $events = $workflow->inbox;
        $workflow->inbox = [];
        if (++$workflow->turns > self::MOST_TURNS) {
            throw new LogicException(
                "Workflow '{$workflow->name}' took "
                . self::MOST_TURNS
                . ' turns. Is it an endless loop? A long-running '
                . 'workflow has to call continueAsNew() from time to time.',
            );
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
                    'executionId' => ['value' => $workflow->executionId],
                    'pastEvents' => $workflow->history,
                    'newEvents' => [$turn, ...$events],
                ],
            ],
            'WorkflowResponse',
        );

        $known = $workflow->patches();
        $patches = $answer['version']['patches'] ?? [];
        $isMissing = array_key_exists('workflowVersionNotAvailable', $answer['actions'][0] ?? []);
        // Dapr replaces the history of a workflow that continues as new before it compares the patches.
        $continues = array_any(
            $answer['actions'],
            static fn(array $action): bool => (
                ($action['completeWorkflow']['workflowStatus'] ?? 0) === self::CONTINUED_AS_NEW
            ),
        );
        if ($isMissing || !$continues && array_diff_assoc($known, $patches) !== []) {
            $workflow->inbox = [...$events, ...$workflow->inbox];
            $workflow->isStalled = true;

            return;
        }
        $turn['workflowStarted'] = ['version' => [
            'name' => $answer['version']['name'] ?? null,
            'patches' => array_slice($patches, count($known)),
        ]];
        $workflow->history = [...$workflow->history, $turn, ...$events];
        $workflow->customStatus = $answer['customStatus']['value'] ?? null;
        $wasSuspended = $workflow->status === WorkflowStatus::SUSPENDED;
        foreach ($events as $event) {
            $wasSuspended = match (true) {
                array_key_exists('executionSuspended', $event) => true,
                array_key_exists('executionResumed', $event) => false,
                default => $wasSuspended,
            };
        }
        $workflow->status = $wasSuspended ? WorkflowStatus::SUSPENDED : WorkflowStatus::RUNNING;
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
        self::requireFake($fake, 'Activity', $fields['name'], $appId);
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
    private function startAnother(TestedWorkflow $workflow, int $id, array $fields, string $event, ?string $appId): void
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
        self::requireFake($this->fakeWorkflows[$fields['name']] ?? null, 'Workflow', $fields['name'], $appId);
        if ($this->isActive($fields['instanceId'], $appId)) {
            // Dapr only logs that it dropped the start of an independent workflow
            if ($isChild) {
                $workflow->inbox[] = self::outcome('childWorkflowInstance', $id, null, [
                    'errorType' => 'WorkflowInstanceAlreadyExists',
                    'errorMessage' => "an active workflow with ID '{$fields['instanceId']}' already exists",
                ]);
            }

            return;
        }
        $this->start(
            $fields['name'],
            $fields['input'] ?? null,
            $fields['instanceId'],
            $isChild ? $workflow : null,
            $id,
            $fields['scheduledStartTimestamp'] ?? null,
            $appId,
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
            self::CONTINUED_AS_NEW => WorkflowStatus::CONTINUED_AS_NEW,
            5 => WorkflowStatus::TERMINATED,
            default => WorkflowStatus::FAILED,
        };
        if ($status === WorkflowStatus::CONTINUED_AS_NEW) {
            $workflow->restart(
                $this->nextExecutionId($workflow->id),
                $fields['result'] ?? null,
                $fields['carryoverEvents'],
            );

            return;
        }
        $workflow->status = $status;
        $workflow->result = $fields['result']['value'] ?? null;
        $workflow->failure = $fields['failureDetails'] ?? null;
        $parent = $workflow->parent();
        if ($parent !== null) {
            $parent->inbox[] = self::outcome(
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

    private static function requireFake(?Closure $fake, string $kind, string $name, ?string $appId): void
    {
        if ($appId !== null && $fake === null) {
            throw new LogicException("{$kind} '{$name}' runs in the app '{$appId}'. Give the tester a fake of it.");
        }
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
