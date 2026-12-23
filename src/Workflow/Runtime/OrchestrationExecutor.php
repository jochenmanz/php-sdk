<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Workflow\Runtime\Action\CompleteOrchestration;
use Dapr\Workflow\Runtime\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflow;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Runtime\Action\CreateEventTimeout;
use Dapr\Workflow\Runtime\Action\CreateTimer;
use Dapr\Workflow\Runtime\Action\OrchestrationAction;
use Dapr\Workflow\Runtime\Action\ScheduleTask;
use Dapr\Workflow\Runtime\Action\TerminateOrchestration;
use Dapr\Workflow\Runtime\History\ExecutionStarted;
use Dapr\Workflow\Runtime\History\HistoryEvent;
use Dapr\Workflow\Runtime\History\WorkflowStarted;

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
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — orchestrator replay engine with many event types
// @mago-expect lint:kan-defect — follows from cyclomatic complexity
// @mago-expect lint:too-many-methods — one method per replay phase
class OrchestrationExecutor
{
    /** @var int Seconds of 9999-12-31T23:59:59Z, the last second a protobuf Timestamp can hold */
    private const int MAX_TIMESTAMP_SECONDS = 253_402_300_799;

    private ReplayState $state;

    /**
     * @param string $executionId `WorkflowRequest.executionId`. It changes on every continue-as-new
     *                            generation, which keeps the generations' task execution IDs apart.
     */
    public function __construct(
        private readonly string $instanceId,
        private readonly string $executionId = '',
    ) {
        $this->state = new ReplayState();
    }

    /**
     * Execute an orchestrator with history replay. Every call starts from a fresh `ReplayState`: nothing, custom
     * status included, carries over from an earlier call on the same executor.
     *
     * @param callable $orchestrator The workflow function
     * @param mixed    $input        Workflow input
     * @param list<HistoryEvent> $pastEvents History events to replay
     * @param list<HistoryEvent> $newEvents New events to process
     */
    public function execute(
        callable $orchestrator,
        mixed $input,
        array $pastEvents = [],
        array $newEvents = [],
    ): OrchestrationResult {
        $this->state = new ReplayState();
        $this->state->currentDateTime = self::startTime([...$pastEvents, ...$newEvents]);

        foreach ($pastEvents as $event) {
            $this->state->apply($event, replay: true);
        }
        foreach ($newEvents as $event) {
            $this->state->apply($event, replay: false);
        }

        if ($this->state->isTerminated) {
            return new OrchestrationResult(actions: [0 => new TerminateOrchestration($this->state->terminationOutput)]);
        }

        $this->state->isReplaying = $pastEvents !== [];
        $context = new WorkflowContext($this->instanceId, $this);
        try {
            // @mago-expect analysis:mixed-assignment — workflow outputs intentionally accept arbitrary application values
            [$completed, $output] = $this->run($orchestrator, $context, $input);
        } catch (ContinueAsNewException) {
            // Recorded in the state when it was thrown; the check below decides, so a swallowed one counts too
            [$completed, $output] = [false, null];
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable $failure) {
            // Suspended, the workflow may not end yet; the failure comes up again after the resume
            [$completed, $output] = $this->state->isSuspended ? [false, null] : throw $failure;
        }
        $this->state->isReplaying = false;

        // A suspended workflow does nothing. Its next turn, after the resume, comes to the same result again.
        if ($this->state->isSuspended) {
            return new OrchestrationResult(customStatus: $this->state->customStatus);
        }

        // Continuing as new discards whatever the generation had scheduled, and its custom status. Events that it has
        // not consumed go on to the next one.
        if ($this->state->continuation !== null) {
            return new OrchestrationResult(actions: [
                0 => $this->state->continuation->carrying($this->state->unconsumedEvents()),
            ]);
        }

        if ($completed) {
            $this->state->pendingActions[$this->state->nextTaskId++] = new CompleteOrchestration($output);
        }

        return new OrchestrationResult(actions: $this->state->pendingActions, customStatus: $this->state->customStatus);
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
        self::collectLeaves($root, $leaves);

        return iterator_to_array($leaves, preserve_keys: false);
    }

    /**
     * @param \SplObjectStorage<Task, null> $leaves
     */
    private static function collectLeaves(Task $task, \SplObjectStorage $leaves): void
    {
        if (!$task instanceof CompositeTask || $task->isCompleted()) {
            $leaves->offsetSet($task);

            return;
        }
        foreach ($task->getChildren() as $child) {
            self::collectLeaves($child, $leaves);
        }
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

        if ($leaf instanceof EventWaitTask) {
            return $this->eventTransition($leaf, $waitingForEvent);
        }

        if ($leaf instanceof RetryingTask) {
            return $this->retryTransition($leaf);
        }

        $failure = $this->state->completedTaskFailures[$leaf->taskId] ?? null;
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

        $completed = $this->state->completedTaskResults[$leaf->taskId] ?? null;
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
            $fired = $this->state->completedTaskResults[$timerTaskId] ?? null;

            return (
                $fired === null
                    ? null
                    : ['order' => $fired['at']->order, 'apply' => fn() => $this->scheduleRetryAttempt($chain)]
            );
        }

        $failure = $this->state->completedTaskFailures[$chain->attemptTaskId()] ?? null;
        if ($failure !== null) {
            return [
                'order' => $failure['at']->order,
                'apply' => fn() => $this->onAttemptFailed($chain, $failure['failure'], $failure['at']),
            ];
        }

        $completed = $this->state->completedTaskResults[$chain->attemptTaskId()] ?? null;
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

        $timerTaskId = $this->allocate(TaskKind::Timer, null, fn(): OrchestrationAction => $this->retryTimer(
            $chain,
            $fireAt,
        ));
        $chain->waitForTimer($timerTaskId);
    }

    /**
     * The timer between two attempts, with the origin the sidecar records for it: the activity's task
     * execution ID, or the first attempt's instance ID for a child workflow.
     */
    private function retryTimer(RetryingTask $chain, \DateTimeImmutable $fireAt): OrchestrationAction
    {
        $name = $chain->name . '-retry';

        return $chain->kind === TaskKind::ChildWorkflow
            ? new CreateChildWorkflowRetryTimer(
                $name,
                $fireAt,
                $this->childInstanceId($chain->taskId, $chain->instanceId),
            )
            : new CreateActivityRetryTimer($name, $fireAt, $this->taskExecutionId($chain->taskId));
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
        $chain->startNextAttempt($this->allocate(
            $chain->kind,
            $chain->name,
            fn(int $attemptTaskId): OrchestrationAction => $this->retryAttempt($chain, $attemptTaskId),
        ));
    }

    private function retryAttempt(RetryingTask $chain, int $taskId): OrchestrationAction
    {
        if ($chain->kind === TaskKind::Activity) {
            return new ScheduleTask($chain->name, $chain->input, $this->taskExecutionId($chain->taskId));
        }

        return new CreateChildWorkflow(
            $this->childInstanceId($taskId, $chain->instanceId),
            $chain->name,
            $chain->input,
            $chain->version,
            retryParentInstanceId: $this->childInstanceId($chain->taskId, $chain->instanceId),
        );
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
    private function eventTransition(EventWaitTask $wait, array &$waitingForEvent): ?array
    {
        $next = null;

        $key = ReplayState::eventKey($wait->name);
        $event = ($waitingForEvent[$key] ?? null) !== null ? null : $this->state->receivedEvents[$key][0] ?? null;
        $waitingForEvent[$key] = true;
        if ($event !== null) {
            $next = [
                'order' => $event['at']->order,
                'apply' => function () use ($wait, $event, $key): void {
                    array_shift($this->state->receivedEvents[$key]);
                    $wait->complete($event['value'], $event['at']);
                },
            ];
        }

        $timeout = $wait->timeoutTaskId !== null
            ? $this->state->completedTaskResults[$wait->timeoutTaskId] ?? null
            : null;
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
            $this->state->currentDateTime = $at->time;
        }
        $this->state->isReplaying = $at->replay;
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
    private function isRecorded(int $taskId, TaskKind $kind, ?string $name = null): bool
    {
        $recorded = $this->state->scheduled[$taskId] ?? null;
        if ($recorded === null) {
            return false;
        }

        $nameChanged = $recorded['name'] !== null && $name !== null && $recorded['name'] !== $name;
        if ($recorded['kind'] !== $kind || $nameChanged) {
            throw new NonDeterministicWorkflowException(
                $taskId,
                $recorded['kind']->value,
                $recorded['name'],
                $kind->value,
                $name,
            );
        }

        return true;
    }

    /**
     * Takes the next sequence ID for a task of this kind and name, and queues its action unless history already holds
     * the ID. Every task the orchestrator awaits gets its ID here, in the order the code reaches it: replays rely on
     * that order.
     *
     * The action is built lazily, because only an ID history has not recorded needs one: what it derives (a child
     * instance ID, a task execution ID) must not be computed for a call that history already holds.
     *
     * @param \Closure(int): OrchestrationAction $action Receives the allocated ID
     *
     * @throws NonDeterministicWorkflowException When history holds another kind of task at the ID
     */
    private function allocate(TaskKind $kind, ?string $name, \Closure $action): int
    {
        $taskId = $this->state->nextTaskId++;
        if (!$this->isRecorded($taskId, $kind, $name)) {
            $this->state->pendingActions[$taskId] = $action($taskId);
        }

        return $taskId;
    }

    /**
     * Schedule a task (activity call). With a retry policy the returned task runs the whole retry
     * chain: only the first attempt is scheduled here, and the executor adds the retry timers and
     * later attempts as it reaches the failures in history.
     */
    public function scheduleTask(string $name, mixed $input, ?RetryPolicy $retryPolicy = null): Task
    {
        $taskId = $this->allocate(
            TaskKind::Activity,
            $name,
            fn(int $id): OrchestrationAction => new ScheduleTask($name, $input, $this->taskExecutionId($id)),
        );

        if ($retryPolicy === null) {
            return new Task(taskId: $taskId, type: TaskKind::Activity, name: $name);
        }

        return new RetryingTask($taskId, TaskKind::Activity, $name, $input, $retryPolicy, $this->getCurrentDateTime());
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
        $recorded = $this->state->scheduled[$firstAttemptTaskId]['taskExecutionId'] ?? null;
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
        $taskId = $this->allocate(
            TaskKind::ChildWorkflow,
            $name,
            fn(int $id): OrchestrationAction => new CreateChildWorkflow(
                $this->childInstanceId($id, $instanceId),
                $name,
                $input,
                $version,
            ),
        );

        if ($retryPolicy === null) {
            return new Task(taskId: $taskId, type: TaskKind::ChildWorkflow, name: $name);
        }

        return new RetryingTask(
            $taskId,
            TaskKind::ChildWorkflow,
            $name,
            $input,
            $retryPolicy,
            $this->getCurrentDateTime(),
            $instanceId,
            $version,
        );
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
        return $this->createTimerAt($this->getCurrentDateTime()->modify("+{$seconds} seconds"));
    }

    /**
     * A timer that fires at `$fireAt`; a time in the past fires on the next turn.
     */
    public function createTimerAt(\DateTimeImmutable $fireAt): Task
    {
        $taskId = $this->allocate(TaskKind::Timer, null, static fn(): OrchestrationAction => new CreateTimer($fireAt));

        return new Task(taskId: $taskId, type: TaskKind::Timer, name: 'timer');
    }

    /**
     * Wait for an external event, optionally scheduling a timer to bound the wait.
     *
     * @return EventWaitTask Declared as `Task` so that a subclass overriding this method with `: Task` still loads
     */
    public function waitForEvent(string $eventName, ?int $timeoutSeconds = null): Task
    {
        if ($timeoutSeconds !== null && $timeoutSeconds < 0) {
            throw new \InvalidArgumentException('Event timeout must be a non-negative number of seconds.');
        }

        $taskId = $timeoutSeconds === null || $this->hasEarlyEvent($eventName)
            ? null
            : $this->allocate(
                TaskKind::Timer,
                null,
                fn(): OrchestrationAction => new CreateEventTimeout(
                    $this->getCurrentDateTime()->modify("+{$timeoutSeconds} seconds"),
                    $eventName,
                ),
            );

        return $this->state->eventWaits[] = new EventWaitTask($eventName, timeoutTaskId: $taskId);
    }

    /**
     * Whether an unclaimed event is already in history at the point where the orchestrator reaches
     * the wait, so the wait needs no timeout timer. Every earlier wait for the same event that is still pending
     * claims one, whether it has a timer or not.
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
        $key = ReplayState::eventKey($eventName);
        $claimed = count(array_filter(
            $this->state->eventWaits,
            static fn(Task $wait): bool => ReplayState::eventKey($wait->name) === $key && !$wait->isCompleted(),
        ));
        $candidate = $this->state->receivedEvents[$key][$claimed] ?? null;
        if ($candidate === null) {
            return false;
        }

        $recorded = $this->state->scheduled[$this->state->nextTaskId] ?? null;

        return $recorded === null || $candidate['at']->order < $recorded['order'];
    }

    /**
     * @internal called by {@see WorkflowContext::continueAsNew()}
     */
    public function continueAsNew(mixed $newInput): never
    {
        $this->state->continueAsNew($newInput);

        throw new ContinueAsNewException($newInput);
    }

    public function setCustomStatus(mixed $status): void
    {
        $this->state->customStatus = $status;
    }

    public function getCustomStatus(): mixed
    {
        return $this->state->customStatus;
    }

    public function isReplaying(): bool
    {
        return $this->state->isReplaying;
    }

    /**
     * Deterministic orchestrator time: the time of the turn in which the latest
     * resumed task completed, or the workflow start time before any task.
     */
    public function getCurrentDateTime(): \DateTimeImmutable
    {
        return $this->state->currentDateTime ??= new \DateTimeImmutable('now');
    }

    /**
     * Version 2 (the default) uses a distinct call ordinal. Version 1 uses the next task position,
     * which repeats until a task is scheduled.
     */
    public function getRandomId(string $purpose = '', int $version = 2): string
    {
        $position = match ($version) {
            1 => $this->state->nextTaskId,
            2 => $this->state->randomIdSequence++,
            default => throw new \InvalidArgumentException("Unsupported random ID version: {$version}"),
        };
        return hash('sha256', $this->instanceId . '-' . $purpose . '-' . $position);
    }

    /**
     * The orchestration's start time: the scheduled start of the first execution that has one, otherwise the
     * timestamp of the first turn.
     *
     * @param list<HistoryEvent> $events
     */
    private static function startTime(array $events): ?\DateTimeImmutable
    {
        foreach ($events as $event) {
            if ($event->data instanceof ExecutionStarted && $event->data->scheduledTime !== null) {
                return $event->data->scheduledTime;
            }
        }
        foreach ($events as $event) {
            if ($event->data instanceof WorkflowStarted && $event->timestamp !== null) {
                return $event->timestamp;
            }
        }

        return null;
    }
}
