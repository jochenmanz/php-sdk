<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Orchestrator executor that implements the event-sourcing replay pattern.
 *
 * This class manages the execution of workflow orchestrators by replaying
 * history events and processing new events. It uses PHP generators for
 * pausable execution.
 *
 * Replay model: On each invocation, the orchestrator function is re-executed
 * from the start. Completed tasks are immediately resolved from history,
 * allowing the generator to advance past them. Pending tasks cause the
 * generator to pause, and execution stops.
 */
// @mago-expect lint:cyclomatic-complexity — orchestrator replay engine with many event types
// @mago-expect lint:kan-defect — follows from cyclomatic complexity
// @mago-expect lint:too-many-methods — one method per replay phase
// @mago-expect lint:too-many-properties — stateful replay engine
class OrchestrationExecutor
{
    /** @var int Seconds of 9999-12-31T23:59:59Z, the last second a protobuf Timestamp can hold */
    private const int MAX_TIMESTAMP_SECONDS = 253_402_300_799;

    /** @var array<int, array{kind: string, name: ?string, order: int, taskExecutionId: ?string}> What history recorded at each scheduled sequence ID, and its position */
    private array $scheduled = [];

    /** @var array<int, array{value: mixed, at: TaskResolution}> */
    private array $completedTaskResults = [];

    /** @var array<int, array{failure: FailureDetails, at: TaskResolution}> */
    private array $completedTaskFailures = [];

    /** @var array<string, list<array{value: mixed, at: TaskResolution}>> FIFO per event name */
    private array $receivedEvents = [];

    /** @var list<Task> Event waits that skipped their timeout timer because the event was already there */
    private array $earlyEventWaits = [];

    /** @var array<int, array{type: string, taskId: int, ...}> */
    private array $pendingActions = [];

    /** @var list<array{0: array<array-key, mixed>, 1: bool}> Events received while suspended, applied on resume */
    private array $suspendedEvents = [];

    private mixed $customStatus = null;
    private bool $isReplaying = false;
    private bool $isSuspended = false;
    private ?array $terminatedWith = null;
    private int $nextTaskId = 1;
    private int $nextHistoryOrder = 0;
    private int $randomIdSequence = 0;
    private ?\DateTimeImmutable $currentDateTime = null;
    private ?\DateTimeImmutable $turnTime = null;

    /**
     * @param string $executionId `WorkflowRequest.executionId`. It changes on every continue-as-new
     *                            generation, which keeps the generations' task execution IDs apart.
     */
    public function __construct(
        private readonly string $instanceId,
        private readonly string $executionId = '',
    ) {}

    /**
     * Execute an orchestrator with history replay.
     *
     * @param callable $orchestrator The workflow function
     * @param mixed    $input        Workflow input
     * @param list<array<array-key, mixed>> $pastEvents History events to replay
     * @param list<array<array-key, mixed>> $newEvents New events to process
     */
    public function execute(
        callable $orchestrator,
        mixed $input,
        array $pastEvents = [],
        array $newEvents = [],
    ): OrchestrationResult {
        $this->reset();
        $this->currentDateTime = $this->extractStartTime($pastEvents, $newEvents);

        foreach ($pastEvents as $event) {
            $this->applyEvent($event, replay: true);
        }
        foreach ($newEvents as $event) {
            $this->applyEvent($event, replay: false);
        }

        if ($this->terminatedWith !== null) {
            return new OrchestrationResult(actions: [0 => [
                'type' => 'completeOrchestration',
                'status' => 'terminated',
                'result' => $this->terminatedWith['output'],
            ]]);
        }

        $this->isReplaying = $pastEvents !== [];
        $context = new WorkflowContext($this->instanceId, $this);
        // @mago-expect analysis:mixed-assignment — workflow outputs intentionally accept arbitrary application values
        [$completed, $output] = $this->run($orchestrator, $context, $input);
        $this->isReplaying = false;

        if ($completed) {
            $id = $this->nextTaskId++;
            $this->pendingActions[$id] = [
                'type' => 'completeOrchestration',
                'taskId' => $id,
                'status' => 'completed',
                'result' => $output,
            ];
        }

        return new OrchestrationResult(
            actions: $this->isSuspended ? [] : $this->pendingActions,
            customStatus: $this->customStatus,
        );
    }

    private function reset(): void
    {
        $this->scheduled = [];
        $this->completedTaskResults = [];
        $this->completedTaskFailures = [];
        $this->receivedEvents = [];
        $this->earlyEventWaits = [];
        $this->pendingActions = [];
        $this->suspendedEvents = [];
        $this->isSuspended = false;
        $this->terminatedWith = null;
        $this->nextTaskId = 1;
        $this->nextHistoryOrder = 0;
        $this->randomIdSequence = 0;
        $this->turnTime = null;
    }

    /**
     * Fold one history event into the replay state.
     */
    private function applyEvent(array $event, bool $replay): void
    {
        // @mago-expect analysis:mixed-assignment — history discriminators are compared below without coercion
        $type = $event['type'] ?? '';
        // @mago-expect analysis:mixed-assignment — history timestamps are narrowed with instanceof before use
        $timestamp = $event['timestamp'] ?? null;

        if ($type === 'workflowStarted' && $timestamp instanceof \DateTimeImmutable) {
            $this->turnTime = $timestamp;
            return;
        }

        if ($this->isSuspended && !in_array($type, ['executionResumed', 'executionTerminated'], true)) {
            $this->suspendedEvents[] = [$event, $replay];
            return;
        }

        $at = new TaskResolution(
            time: $this->turnTime ?? ($timestamp instanceof \DateTimeImmutable ? $timestamp : null),
            replay: $replay,
            order: $this->nextHistoryOrder++,
        );

        switch ($type) {
            case 'taskScheduled':
                $this->recordScheduled($event, 'activity', $at);
                break;

            case 'childWorkflowInstanceCreated':
                $this->recordScheduled($event, 'childWorkflow', $at);
                break;

            case 'timerCreated':
                $this->recordScheduled($event, 'timer', $at);
                break;

            case 'taskCompleted':
            case 'timerFired':
            case 'childWorkflowInstanceCompleted':
                /** @var int $taskId History task IDs are integer sequence numbers. */
                $taskId = $event['taskId'];
                $this->completedTaskResults[$taskId] = ['value' => $event['result'] ?? null, 'at' => $at];
                break;

            case 'taskFailed':
            case 'childWorkflowInstanceFailed':
                /** @var int $taskId History task IDs are integer sequence numbers. */
                $taskId = $event['taskId'];
                /** @var array<array-key, mixed> $failureDetails */
                $failureDetails = $event['failureDetails'] ?? [];
                $this->completedTaskFailures[$taskId] = [
                    'failure' => FailureDetails::fromHistory($failureDetails),
                    'at' => $at,
                ];
                break;

            case 'eventRaised':
                /** @var string $eventName */
                $eventName = $event['eventName'];
                $this->receivedEvents[$eventName][] = ['value' => $event['data'] ?? null, 'at' => $at];
                break;

            case 'executionSuspended':
                $this->isSuspended = true;
                break;

            case 'executionResumed':
                $this->isSuspended = false;
                $buffered = $this->suspendedEvents;
                $this->suspendedEvents = [];
                foreach ($buffered as [$bufferedEvent, $bufferedReplay]) {
                    $this->applyEvent($bufferedEvent, $bufferedReplay);
                }
                break;

            case 'executionTerminated':
                $this->terminatedWith = ['output' => $event['output'] ?? null];
                break;
        }
    }

    /**
     * @return array{0: bool, 1: mixed} [completed, output]
     */
    private function run(callable $orchestrator, WorkflowContext $context, mixed $input): array
    {
        // @mago-expect analysis:mixed-assignment — orchestrators may return arbitrary output or a generator, distinguished below
        $generator = $orchestrator($context, $input);

        if (!$generator instanceof \Generator) {
            return [true, $generator];
        }

        // send()/throw() advance the generator themselves, so foreach would skip yields
        while ($generator->valid()) {
            // @mago-expect analysis:mixed-assignment — generator yields are validated as Task immediately below
            $task = $generator->current();
            if (!$task instanceof Task) {
                throw new \LogicException('Orchestrators must only yield tasks returned by the WorkflowContext.');
            }

            // A task that already has an outcome answers again without touching the clock or history.
            if (!$task->isCompleted() && !$this->resolve($task)) {
                return [false, null];
            }

            $failure = $task->getException();
            if ($failure !== null) {
                $generator->throw($failure);
                continue;
            }
            $generator->send($task->getResult());
        }

        return [true, $generator->getReturn()];
    }

    /**
     * Resolve the yielded task from history. Returns false when it stays pending.
     *
     * Every transition inside the yielded tree is applied in ascending history position across
     * all of its leaves, and the walk stops as soon as the root is resolved. Tasks outside the
     * tree are not advanced. Because the order follows history and never array position, the
     * sequence IDs a transition allocates (a retry chain's timer and next attempt) come out the
     * same on every replay.
     */
    private function resolve(Task $root): bool
    {
        $cursor = -1;

        while (true) {
            if ($root instanceof CompositeTask) {
                $root->evaluate($cursor);
            }
            if ($root->isCompleted()) {
                $this->resumeAt($root->getResolution());
                return true;
            }

            $next = $this->nextTransition($root, $cursor);
            if ($next === null) {
                return false;
            }

            ['order' => $order, 'apply' => $apply] = $next;
            $apply();
            $cursor = max($cursor, $order);
        }
    }

    /**
     * The earliest transition of any leaf in the tree under $root.
     *
     * A leaf that already has an outcome but lies beyond the cursor counts as a transition that
     * only moves the cursor, so the composite sees it at its place in history.
     *
     * @return ?array{order: int, apply: \Closure(): void}
     */
    private function nextTransition(Task $root, int $cursor): ?array
    {
        $next = null;
        $waitingForEvent = [];

        foreach ($this->leavesOf($root) as $leaf) {
            $candidate = $this->transitionOf($leaf, $cursor, $waitingForEvent);
            if ($candidate !== null && ($next === null || $candidate['order'] < $next['order'])) {
                $next = $candidate;
            }
        }

        return $next;
    }

    /**
     * The tasks under $root that resolve on their own, in depth-first child order. Resolved
     * composites count as leaves, and a task reachable twice appears once.
     *
     * @return list<Task>
     */
    private function leavesOf(Task $root): array
    {
        /** @var \SplObjectStorage<Task, null> $leaves */
        $leaves = new \SplObjectStorage();
        $collect = static function (Task $task) use (&$collect, $leaves): void {
            if ($task instanceof CompositeTask && !$task->isCompleted()) {
                foreach ($task->getChildren() as $child) {
                    $collect($child);
                }
                return;
            }
            $leaves->offsetSet($task);
        };
        $collect($root);

        return iterator_to_array($leaves, preserve_keys: false);
    }

    /**
     * @param array<string, true> $waitingForEvent Event names whose first pending wait was already visited
     * @return ?array{order: int, apply: \Closure(): void}
     */
    private function transitionOf(Task $leaf, int $cursor, array &$waitingForEvent): ?array
    {
        if ($leaf->isCompleted()) {
            $order = $leaf->getResolution()->order ?? -1;

            return $order > $cursor ? ['order' => $order, 'apply' => static function (): void {}] : null;
        }

        if ($leaf->type === 'event') {
            return $this->eventTransition($leaf, $waitingForEvent);
        }

        if ($leaf instanceof RetryingTask) {
            return $this->retryTransition($leaf);
        }

        $failure = $this->completedTaskFailures[$leaf->taskId] ?? null;
        if ($failure !== null) {
            $exception = new TaskFailedException($leaf->name, $leaf->type, $failure['failure']);

            return [
                'order' => $failure['at']->order,
                'apply' => static fn() => $leaf->fail(
                    $failure['failure']->errorType,
                    $failure['failure']->errorMessage,
                    $exception,
                    $failure['at'],
                ),
            ];
        }

        $completed = $this->completedTaskResults[$leaf->taskId] ?? null;
        if ($completed !== null) {
            return [
                'order' => $completed['at']->order,
                'apply' => static fn() => $leaf->complete($completed['value'], $completed['at']),
            ];
        }

        return null;
    }

    /**
     * The next step of a retry chain, read from the history of the attempt or timer in flight:
     * the attempt succeeded or failed, or the retry timer fired. Applying a step may allocate
     * sequence IDs (the timer, or the next attempt), so the chain only moves when the executor
     * reaches its step in ascending history position.
     *
     * @return ?array{order: int, apply: \Closure(): void}
     */
    private function retryTransition(RetryingTask $chain): ?array
    {
        $timerTaskId = $chain->timerTaskId();
        if ($timerTaskId !== null) {
            $fired = $this->completedTaskResults[$timerTaskId] ?? null;

            return (
                $fired === null
                    ? null
                    : ['order' => $fired['at']->order, 'apply' => fn() => $this->scheduleRetryAttempt($chain)]
            );
        }

        $failure = $this->completedTaskFailures[$chain->attemptTaskId()] ?? null;
        if ($failure !== null) {
            return [
                'order' => $failure['at']->order,
                'apply' => fn() => $this->onAttemptFailed($chain, $failure['failure'], $failure['at']),
            ];
        }

        $completed = $this->completedTaskResults[$chain->attemptTaskId()] ?? null;
        if ($completed !== null) {
            return [
                'order' => $completed['at']->order,
                'apply' => static fn() => $chain->complete($completed['value'], $completed['at']),
            ];
        }

        return null;
    }

    /**
     * Attempt n failed: give up with its exception, or arm the retry timer.
     *
     * The timer fires at the orchestration time of the turn that delivered the failure plus
     * delay(n); no wall clock is read. A deadline past the last protobuf Timestamp
     * (9999-12-31T23:59:59.999999999Z) cannot be sent, and a timer that far out is a retry that never
     * happens, so the chain gives up with this attempt's failure instead of clamping.
     *
     * @throws NonDeterministicWorkflowException When history holds another kind of task at the timer's ID
     */
    private function onAttemptFailed(RetryingTask $chain, FailureDetails $failure, TaskResolution $at): void
    {
        $exception = new TaskFailedException($chain->name, $chain->type, $failure);
        $decidedAt = $at->time ?? $this->getCurrentDateTime();

        $fireAt = $this->shouldRetry($chain, $exception, $decidedAt)
            ? self::retryDeadline($decidedAt, $chain->policy->delay($chain->attempt()))
            : null;
        if ($fireAt === null) {
            $chain->fail($failure->errorType, $failure->errorMessage, $exception, $at);
            return;
        }

        $timerTaskId = $this->nextTaskId++;
        if (!$this->isRecorded($timerTaskId, 'timer')) {
            $this->pendingActions[$timerTaskId] = [
                'type' => 'createRetryTimer',
                'taskId' => $timerTaskId,
                'name' => $chain->name . '-retry',
                'fireAt' => $fireAt->format(DATE_RFC3339_EXTENDED),
                ...$this->retryTimerOrigin($chain),
            ];
        }
        $chain->waitForTimer($timerTaskId);
    }

    /**
     * What the retry timer is for, as the sidecar records it: the activity's task execution ID, or
     * the first attempt's instance ID for a child workflow.
     *
     * @return array{origin: string, taskExecutionId: string}|array{origin: string, instanceId: string}
     */
    private function retryTimerOrigin(RetryingTask $chain): array
    {
        if ($chain->type === 'childWorkflow') {
            return [
                'origin' => 'childWorkflowRetry',
                'instanceId' => $this->childInstanceId($chain->taskId, $chain->instanceId),
            ];
        }

        return ['origin' => 'activityRetry', 'taskExecutionId' => $this->taskExecutionId($chain->taskId)];
    }

    /**
     * Whether a failed attempt is retried. The checks run in B5 order, so a policy's `handle`
     * only sees failures that could still be retried.
     */
    private function shouldRetry(RetryingTask $chain, TaskFailedException $failure, \DateTimeImmutable $decidedAt): bool
    {
        $policy = $chain->policy;

        if ($chain->attempt() >= $policy->maxAttempts) {
            return false;
        }
        // A failed replay check is not a transient fault: another attempt would fail the same way.
        if ($failure->isNonRetriable || $failure->errorType === NonDeterministicWorkflowException::class) {
            return false;
        }
        if ($policy->handle !== null && !($policy->handle)($failure)) {
            return false;
        }

        // Orchestration times only: the window is measured between two history timestamps.
        return (
            $policy->retryTimeout === null
            || (self::microseconds($decidedAt) - self::microseconds($chain->startedAt))
            <= ($policy->retryTimeout * 1000)
        );
    }

    /**
     * The retry timer fired: schedule the next attempt. An activity attempt carries the chain's task
     * execution ID. A child-workflow attempt gets its own instance ID (the explicit one, reused, when
     * given) and points back at the first attempt's instance ID.
     *
     * @throws NonDeterministicWorkflowException When history holds another task at the attempt's ID
     */
    private function scheduleRetryAttempt(RetryingTask $chain): void
    {
        $taskId = $this->nextTaskId++;
        if (!$this->isRecorded($taskId, $chain->type, $chain->name)) {
            $this->pendingActions[$taskId] = $chain->type === 'childWorkflow'
                ? [
                    ...$this->childWorkflowAction(
                        $taskId,
                        $chain->name,
                        $chain->input,
                        $chain->instanceId,
                        $chain->version,
                    ),
                    'retryParentInstanceId' => $this->childInstanceId($chain->taskId, $chain->instanceId),
                ]
                : [
                    'type' => 'scheduleTask',
                    'taskId' => $taskId,
                    'name' => $chain->name,
                    'input' => $chain->input,
                    'taskExecutionId' => $this->taskExecutionId($chain->taskId),
                ];
        }
        $chain->startNextAttempt($taskId);
    }

    private static function microseconds(\DateTimeImmutable $time): int
    {
        return ((int) $time->format('U') * 1_000_000) + (int) $time->format('u');
    }

    /**
     * $time plus $milliseconds, or null when the result lies after the last protobuf Timestamp. The
     * comparison is on whole seconds, so no addition can overflow even for a delay of PHP_INT_MAX.
     */
    private static function retryDeadline(\DateTimeImmutable $time, int $milliseconds): ?\DateTimeImmutable
    {
        $seconds = (int) $time->format('U');
        $microseconds = (int) $time->format('u') + (($milliseconds % 1000) * 1000);
        $added = intdiv($milliseconds, 1000) + intdiv($microseconds, 1_000_000);
        if ($added > (self::MAX_TIMESTAMP_SECONDS - $seconds)) {
            return null;
        }

        return $time->setTimestamp($seconds + $added)->modify('+' . ($microseconds % 1_000_000) . ' microseconds');
    }

    /**
     * An event wait resolves when its event is raised or its timeout timer fires, whichever has
     * the earlier history position. The oldest unconsumed event goes to the first pending wait
     * for that name in child order, so a wait that timed out before the event arrived leaves it
     * to the next one.
     *
     * @param array<string, true> $waitingForEvent
     * @return ?array{order: int, apply: \Closure(): void}
     */
    private function eventTransition(Task $wait, array &$waitingForEvent): ?array
    {
        $next = null;

        $event = ($waitingForEvent[$wait->name] ?? null) !== null ? null : $this->receivedEvents[$wait->name][0] ?? null;
        $waitingForEvent[$wait->name] = true;
        if ($event !== null) {
            $next = [
                'order' => $event['at']->order,
                'apply' => function () use ($wait, $event): void {
                    array_shift($this->receivedEvents[$wait->name]);
                    $wait->complete($event['value'], $event['at']);
                },
            ];
        }

        $timeout = $wait->taskId >= 0 ? $this->completedTaskResults[$wait->taskId] ?? null : null;
        if ($timeout !== null && ($next === null || $timeout['at']->order < $next['order'])) {
            $exception = new ExternalEventTimeoutException($wait->name);
            $next = [
                'order' => $timeout['at']->order,
                'apply' => static fn() => $wait->fail(
                    $exception::class,
                    $exception->getMessage(),
                    $exception,
                    $timeout['at'],
                ),
            ];
        }

        return $next;
    }

    /**
     * Resume orchestrator time and replay flag at the history event that resolved a task.
     */
    private function resumeAt(?TaskResolution $at): void
    {
        if ($at === null) {
            return;
        }
        if ($at->time !== null) {
            $this->currentDateTime = $at->time;
        }
        $this->isReplaying = $at->replay;
    }

    /**
     * Remember what history recorded at a sequence ID, and where. Timers of every origin are one
     * kind and carry no name; an activity or child workflow without a name matches on kind only.
     * An activity also keeps the task execution ID the sidecar recorded for it, if any.
     */
    private function recordScheduled(array $event, string $kind, TaskResolution $at): void
    {
        /** @var int $taskId History task IDs are integer sequence numbers. */
        $taskId = $event['taskId'];
        $this->scheduled[$taskId] = [
            'kind' => $kind,
            'name' => $kind === 'timer' ? null : ((string) ($event['name'] ?? '') ?: null),
            'order' => $at->order,
            'taskExecutionId' => $kind === 'activity' ? self::recordedTaskExecutionId($event) : null,
        ];
    }

    /**
     * The task execution ID a `taskScheduled` event carries, or null when it carries none. Only an
     * empty string counts as none; every other value, "0" included, is preserved.
     */
    private static function recordedTaskExecutionId(array $event): ?string
    {
        $recorded = (string) ($event['taskExecutionId'] ?? '');

        return $recorded === '' ? null : $recorded;
    }

    /**
     * Whether history already holds this sequence ID, so no action is emitted for it.
     *
     * A recorded ID must match what the code allocates it to now: same kind and, when both sides
     * know one, same activity or child-workflow name. Otherwise replay would resolve the task
     * from another task's history event.
     *
     * @throws NonDeterministicWorkflowException
     */
    private function isRecorded(int $taskId, string $kind, ?string $name = null): bool
    {
        $recorded = $this->scheduled[$taskId] ?? null;
        if ($recorded === null) {
            return false;
        }

        $nameChanged = $recorded['name'] !== null && $name !== null && $recorded['name'] !== $name;
        if ($recorded['kind'] !== $kind || $nameChanged) {
            throw new NonDeterministicWorkflowException($taskId, $recorded['kind'], $recorded['name'], $kind, $name);
        }

        return true;
    }

    /**
     * Schedule a task (activity call). With a retry policy the returned task runs the whole retry
     * chain: only the first attempt is scheduled here, and the executor adds the retry timers and
     * later attempts as it reaches the failures in history.
     */
    public function scheduleTask(string $name, mixed $input, ?RetryPolicy $retryPolicy = null): Task
    {
        $taskId = $this->nextTaskId++;

        if (!$this->isRecorded($taskId, 'activity', $name)) {
            $this->pendingActions[$taskId] = [
                'type' => 'scheduleTask',
                'taskId' => $taskId,
                'name' => $name,
                'input' => $input,
                'taskExecutionId' => $this->taskExecutionId($taskId),
            ];
        }

        if ($retryPolicy === null) {
            return new Task(taskId: $taskId, type: 'activity', name: $name);
        }

        return new RetryingTask($taskId, 'activity', $name, $input, $retryPolicy, $this->getCurrentDateTime());
    }

    /**
     * The task execution ID of the activity call whose first attempt has this sequence ID.
     *
     * The ID belongs to the logical call, so every attempt of a retrying call must pass the first
     * attempt's sequence ID here, never its own. The value the sidecar recorded on that attempt's
     * `taskScheduled` event wins (durabletask-go refreshes it from history the same way, which
     * keeps reruns and old histories consistent). Otherwise the ID is derived from the instance
     * ID, the execution ID and the sequence ID alone, so every replay computes the same value and
     * continue-as-new generations, which restart the sequence IDs, get different ones. Nothing
     * random or time-based goes into it.
     *
     * @internal Called by the retry chain; orchestrator code cannot reach it.
     */
    public function taskExecutionId(int $firstAttemptTaskId): string
    {
        $recorded = $this->scheduled[$firstAttemptTaskId]['taskExecutionId'] ?? null;
        if ($recorded !== null) {
            return $recorded;
        }

        $bytes = substr(
            hash(
                'sha256',
                implode("\0", ['task-execution-id', $this->instanceId, $this->executionId, $firstAttemptTaskId]),
                binary: true,
            ),
            0,
            16,
        );
        // UUIDv8 (RFC 9562): custom data with the version and variant bits set.
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x80);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Schedule a child workflow. With a retry policy the returned task runs the whole retry chain,
     * as for activities. Every attempt is a new child instance with an ID derived from the attempt's
     * own sequence ID, unless an explicit instance ID is given: that ID is then reused by every
     * attempt, as durabletask-go does.
     */
    public function scheduleChildWorkflow(
        string $name,
        mixed $input,
        ?string $instanceId = null,
        ?string $version = null,
        ?RetryPolicy $retryPolicy = null,
    ): Task {
        $taskId = $this->nextTaskId++;

        if (!$this->isRecorded($taskId, 'childWorkflow', $name)) {
            $this->pendingActions[$taskId] = $this->childWorkflowAction($taskId, $name, $input, $instanceId, $version);
        }

        if ($retryPolicy === null) {
            return new Task(taskId: $taskId, type: 'childWorkflow', name: $name);
        }

        return new RetryingTask(
            $taskId,
            'childWorkflow',
            $name,
            $input,
            $retryPolicy,
            $this->getCurrentDateTime(),
            $instanceId,
            $version,
        );
    }

    /**
     * @return array{type: string, taskId: int, instanceId: string, name: string, input: mixed, version: ?string}
     */
    private function childWorkflowAction(
        int $taskId,
        string $name,
        mixed $input,
        ?string $instanceId,
        ?string $version,
    ): array {
        return [
            'type' => 'createChildWorkflow',
            'taskId' => $taskId,
            'instanceId' => $this->childInstanceId($taskId, $instanceId),
            'name' => $name,
            'input' => $input,
            'version' => $version,
        ];
    }

    /**
     * The instance ID of the child scheduled at this sequence ID: the explicit ID when given,
     * otherwise one derived from the parent's instance ID, its execution ID and the sequence ID.
     *
     * Continue-as-new restarts the sequence IDs under the same instance ID, so without the execution
     * ID a later generation would address the children of an earlier one. A request that carries no
     * execution ID keeps the original instance-ID-and-sequence-ID derivation, which cannot tell the
     * generations apart. The ID is only ever emitted for a call that history has not recorded yet; a
     * child that history already holds keeps the ID it was created with.
     */
    private function childInstanceId(int $taskId, ?string $explicit): string
    {
        if ($explicit !== null) {
            return $explicit;
        }

        $seed = $this->executionId === ''
            ? "{$this->instanceId}-{$taskId}"
            : implode("\0", [$this->instanceId, $this->executionId, $taskId]);

        return 'child-' . substr(hash('sha256', $seed), 0, 32);
    }

    /**
     * Create a timer.
     */
    public function createTimer(int $seconds): Task
    {
        $taskId = $this->nextTaskId++;

        if (!$this->isRecorded($taskId, 'timer')) {
            $this->pendingActions[$taskId] = [
                'type' => 'createTimer',
                'taskId' => $taskId,
                'fireAt' => $this->getCurrentDateTime()->modify("+{$seconds} seconds")->format(DATE_RFC3339_EXTENDED),
            ];
        }

        return new Task(taskId: $taskId, type: 'timer', name: 'timer');
    }

    /**
     * Wait for an external event, optionally scheduling a timer to bound the wait.
     */
    public function waitForEvent(string $eventName, ?int $timeoutSeconds = null): Task
    {
        if ($timeoutSeconds === null) {
            return new Task(taskId: -1, type: 'event', name: $eventName);
        }
        if ($timeoutSeconds < 0) {
            throw new \InvalidArgumentException('Event timeout must be a non-negative number of seconds.');
        }

        if ($this->hasEarlyEvent($eventName)) {
            return $this->earlyEventWaits[] = new Task(taskId: -1, type: 'event', name: $eventName);
        }

        $taskId = $this->nextTaskId++;
        if (!$this->isRecorded($taskId, 'timer')) {
            $this->pendingActions[$taskId] = [
                'type' => 'createEventTimeout',
                'taskId' => $taskId,
                'eventName' => $eventName,
                'fireAt' => $this
                    ->getCurrentDateTime()
                    ->modify("+{$timeoutSeconds} seconds")
                    ->format(DATE_RFC3339_EXTENDED),
            ];
        }

        return new Task(taskId: $taskId, type: 'event', name: $eventName);
    }

    /**
     * Whether an unclaimed event is already in history at the point where the orchestrator reaches
     * the wait, so the wait needs no timeout timer.
     *
     * The decision rests on history order alone, so it is the same on the first run and on every
     * later replay, with or without delivery markers. The first run decides when nothing is recorded
     * at the wait's sequence ID yet: the wait is early if an unclaimed event is already there.
     * Whatever history records at that ID afterwards was scheduled after the events the first run
     * saw. So on replay the next unclaimed event is early only if it precedes that record. An event
     * that follows it was raised after the wait was reached, and the record is the wait's own timer
     * (or, for an early wait, a later task that must not be mistaken for it).
     */
    private function hasEarlyEvent(string $eventName): bool
    {
        $claimed = count(array_filter(
            $this->earlyEventWaits,
            static fn(Task $wait): bool => $wait->name === $eventName && !$wait->isCompleted(),
        ));
        $candidate = $this->receivedEvents[$eventName][$claimed] ?? null;
        if ($candidate === null) {
            return false;
        }

        $recorded = $this->scheduled[$this->nextTaskId] ?? null;

        return $recorded === null || $candidate['at']->order < $recorded['order'];
    }

    public function setCustomStatus(mixed $status): void
    {
        $this->customStatus = $status;
    }

    public function getCustomStatus(): mixed
    {
        return $this->customStatus;
    }

    public function isReplaying(): bool
    {
        return $this->isReplaying;
    }

    /**
     * Deterministic orchestrator time: the time of the turn in which the latest
     * resumed task completed, or the workflow start time before any task.
     */
    public function getCurrentDateTime(): \DateTimeImmutable
    {
        return $this->currentDateTime ??= new \DateTimeImmutable('now');
    }

    /**
     * Version 1 preserves task-position IDs for existing histories.
     * Version 2 uses a distinct call ordinal; pin the version in workflow input.
     */
    public function getRandomId(string $purpose = '', int $version = 1): string
    {
        $position = match ($version) {
            1 => $this->nextTaskId,
            2 => $this->randomIdSequence++,
            default => throw new \InvalidArgumentException("Unsupported random ID version: {$version}"),
        };
        return hash('sha256', $this->instanceId . '-' . $purpose . '-' . $position);
    }

    private function extractStartTime(array $pastEvents, array $newEvents): ?\DateTimeImmutable
    {
        /** @var list<array<array-key, mixed>> $events */
        $events = array_merge($pastEvents, $newEvents);
        foreach ($events as $event) {
            if (($event['type'] ?? '') !== 'executionStarted' || ($event['scheduledTime'] ?? null) === null) {
                continue;
            }
            /** @var string|\DateTimeImmutable $time */
            $time = $event['scheduledTime'];
            if ($time instanceof \DateTimeImmutable) {
                return $time;
            }
            try {
                return new \DateTimeImmutable($time);
            } catch (\Throwable) {
                // @mago-expect lint:no-empty-catch-clause — malformed time string falls through
            }
        }
        foreach ($events as $event) {
            if (
                ($event['type'] ?? '') === 'workflowStarted'
                && ($event['timestamp'] ?? null) instanceof \DateTimeImmutable
            ) {
                // @mago-expect analysis:mixed-return-statement — the same history timestamp was checked with instanceof above
                return $event['timestamp'];
            }
        }
        return null;
    }

    /**
     * @return array<int, array{type: string, taskId: int, ...}>
     */
    public function getPendingActions(): array
    {
        return $this->pendingActions;
    }

    public function clearPendingActions(): void
    {
        $this->pendingActions = [];
    }
}
