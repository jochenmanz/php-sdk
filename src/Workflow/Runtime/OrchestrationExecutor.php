<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Workflow\Runtime\Action\CompleteOrchestration;
use Dapr\Workflow\Runtime\Action\ContinueAsNew;
use Dapr\Workflow\Runtime\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflow;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Runtime\Action\CreateEventTimeout;
use Dapr\Workflow\Runtime\Action\CreateTimer;
use Dapr\Workflow\Runtime\Action\FailOrchestration;
use Dapr\Workflow\Runtime\Action\OrchestrationAction;
use Dapr\Workflow\Runtime\Action\PostponeContinueAsNew;
use Dapr\Workflow\Runtime\Action\ScheduleTask;
use Dapr\Workflow\Runtime\Action\StartIndependentWorkflow;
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
    /** @var int Unix seconds for 9999-12-31T23:59:59Z, the maximum protobuf Timestamp */
    private const int MAX_TIMESTAMP_SECONDS = 253_402_300_799;

    private const int MIN_TIMESTAMP_SECONDS = -62_135_596_800;

    private ReplayState $state;

    /**
     * @param string $executionId `WorkflowRequest.executionId`, which changes on each continue-as-new
     *                            generation to keep generations' task execution IDs distinct.
     * @param ?string $version the named version that the orchestrator implements
     */
    public function __construct(
        private readonly string $instanceId,
        private readonly string $executionId = '',
        private readonly ?string $version = null,
    ) {
        $this->state = new ReplayState();
    }

    /**
     * Execute an orchestrator with history replay. Each call allocates a fresh `ReplayState`, so no state
     * (including custom status) carries over from earlier calls on the same executor.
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

        $this->state->isReplaying = self::hasStarted($pastEvents);
        $context = new WorkflowContext($this->instanceId, $this);
        try {
            // @mago-expect analysis:mixed-assignment — workflow outputs intentionally accept arbitrary application values
            [$completed, $output] = $this->run($orchestrator, $context, $input);
        } catch (ContinueAsNewException) {
            // Recorded in state when thrown; checked below so swallowed exceptions still trigger continue-as-new.
            [$completed, $output] = [false, null];
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable $failure) {
            // While suspended, the workflow cannot finish yet; the failure will recur on resume.
            [$completed, $output] = $this->state->isSuspended ? [false, null] : throw $failure;
        }
        $this->state->isReplaying = false;

        // A suspended workflow emits no actions; its next turn after resume produces the same result.
        if ($this->state->isSuspended) {
            return new OrchestrationResult(customStatus: $this->state->customStatus);
        }

        if ($this->state->mismatch !== null) {
            throw $this->state->mismatch;
        }
        if ($completed || $this->state->continuation !== null) {
            $this->assertNothingLeftInHistory();
        }

        if ($this->state->continuation !== null) {
            return $this->continuing($this->state->continuation);
        }

        if ($completed) {
            $this->state->pendingActions[$this->state->nextTaskId++] = new CompleteOrchestration($output);
        }

        return new OrchestrationResult(actions: $this->state->pendingActions, customStatus: $this->state->customStatus);
    }

    /**
     * Whether the workflow has run in an earlier turn. Dapr may store other events first, for example that the first turn
     * was stalled.
     *
     * @param list<HistoryEvent> $pastEvents
     */
    public static function hasStarted(array $pastEvents): bool
    {
        return array_any($pastEvents, static fn(HistoryEvent $event): bool => $event->data instanceof ExecutionStarted);
    }

    /**
     * @throws NonDeterministicWorkflowException when history holds tasks that this run did not reach before it ended
     */
    private function assertNothingLeftInHistory(): void
    {
        foreach ($this->state->scheduled as $id => $entry) {
            $isPostponed = $this->state->continuation !== null && $entry['name'] === PostponeContinueAsNew::NAME;
            if ($id >= $this->state->nextTaskId && !$isPostponed) {
                throw new NonDeterministicWorkflowException(
                    $id,
                    $entry['kind']->value,
                    $entry['name'],
                    'workflow exit',
                    null,
                );
            }
        }
    }

    /**
     * Continue-as-new discards scheduled actions and custom status, and carries unconsumed events forward. Workflows
     * started in this turn have to be saved first, so the workflow then continues in the next turn.
     */
    private function continuing(ContinueAsNew $continuation): OrchestrationResult
    {
        $starts = $this->pendingStarts();
        if ($starts === []) {
            return new OrchestrationResult(actions: [0 => $continuation->carrying($this->state->unconsumedEvents())]);
        }
        $starts[$this->freeTaskId()] = new PostponeContinueAsNew($this->getCurrentDateTime());

        return new OrchestrationResult(actions: $starts, customStatus: $this->state->customStatus);
    }

    /**
     * The answer for a workflow that failed. The workflows it has started before still start: it already has their IDs.
     */
    public function failed(\Throwable $failure): OrchestrationResult
    {
        // After a mismatch nobody knows what the workflow meant to start.
        $starts = $failure instanceof NonDeterministicWorkflowException ? [] : $this->pendingStarts();

        return new OrchestrationResult(
            actions: $starts
            + [
                $starts === [] ? 0 : $this->freeTaskId() => new FailOrchestration(FailureDetails::fromThrowable(
                    $failure,
                )),
            ],
        );
    }

    /**
     * @return array<int, OrchestrationAction>
     */
    private function pendingStarts(): array
    {
        return array_filter(
            $this->state->pendingActions,
            static fn(OrchestrationAction $action): bool => $action instanceof StartIndependentWorkflow,
        );
    }

    /**
     * The next sequence ID of which history knows nothing. Dapr may have kept a part of a turn that it repeats: the timer
     * of a postponed continue-as-new, or only that it has fired. The same ID again would be rejected, or never fire.
     */
    private function freeTaskId(): int
    {
        do {
            $id = $this->state->nextTaskId++;
        } while (
            array_key_exists($id, $this->state->scheduled) || array_key_exists($id, $this->state->completedTaskResults)
        );

        return $id;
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

        // send()/throw() advance the generator directly; foreach would skip yields.
        while ($generator->valid()) {
            // @mago-expect analysis:mixed-assignment — generator yields are validated as Task immediately below
            $task = $generator->current();
            if (!$task instanceof Task) {
                throw new \LogicException('Orchestrators must only yield tasks returned by the WorkflowContext.');
            }

            // A settled task returns its cached outcome without touching the clock or history.
            if (!$task->isCompleted() && !$this->resolve($task)) {
                // PHP runs finally when a suspended generator is released. Discard actions
                // and errors from that forced unwind, including PHP's ban on yielding there.
                $turn = $this->state;
                $this->state = new ReplayState();
                try {
                    unset($generator);
                } catch (TaskCancelled $cancelled) {
                    throw $cancelled;
                } catch (\Throwable) {
                    // A genuine failure will surface when replay reaches the logical exit.
                    return [false, null];
                } finally {
                    $this->state = $turn;
                }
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
     * Resolve the yielded task from history. Returns false if it remains pending.
     *
     * Transitions within the yielded tree are applied in ascending history order across all leaves,
     * stopping as soon as the root settles. Tasks outside the tree are not advanced. Following history
     * order rather than array order guarantees identical sequence IDs (such as retry timers and next
     * attempts) on every replay.
     */
    private function resolve(Task $root): bool
    {
        if (
            $root instanceof CompositeTask
            && array_all(
                $root->getChildren(),
                static fn(Task $task): bool => (
                    !$task instanceof CompositeTask
                    && !$task instanceof RetryingTask
                    && !$task instanceof EventWaitTask
                ),
            )
        ) {
            return $this->resolveBatch($root);
        }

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
     * Return the earliest transition across all leaves under `$root`.
     *
     * A settled leaf positioned past `$cursor` emits a no-op transition that advances the cursor
     * so composites observe it at its actual position in history.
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
     * Return the next step of a retry chain from the in-flight attempt or timer history.
     * Applying a step may allocate sequence IDs (the timer or next attempt), so the chain advances
     * only when the executor reaches it in ascending history order.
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
     * Handle a failed attempt by either terminating the chain with its exception or arming the retry timer.
     *
     * The timer fires at the orchestration time of the failure delivery turn plus `delay(n)`; the wall
     * clock is never read. Deadlines past the maximum protobuf Timestamp (9999-12-31T23:59:59.999999999Z)
     * cannot be encoded, and represent a retry that would never fire, so the chain fails immediately
     * instead of clamping.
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

        $timerTaskId = $this->allocate(
            TaskKind::Timer,
            $chain->kind === TaskKind::Activity ? 'activityRetry' : 'childWorkflowRetry',
            fn(): OrchestrationAction => $this->retryTimer($chain, $fireAt),
        );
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
            return new ScheduleTask($chain->name, $chain->input, $this->taskExecutionId($chain->taskId), $chain->appId);
        }

        return new CreateChildWorkflow(
            $this->childInstanceId($taskId, $chain->instanceId),
            $chain->name,
            $chain->input,
            retryParentInstanceId: $this->childInstanceId($chain->taskId, $chain->instanceId),
            appId: $chain->appId,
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
                    unset($this->state->pendingWaits[$key][spl_object_id($wait)]);
                    $this->restoreTimeouts($key);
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
                'apply' => function () use ($key, $wait, $exception, $timeout): void {
                    unset($this->state->pendingWaits[$key][spl_object_id($wait)]);
                    $wait->fail($exception::class, $exception->getMessage(), $exception, $timeout['at']);
                },
            ];
        }

        return $next;
    }

    /**
     * A composite claims events in child order. After a claim, check the remaining
     * waits against the remaining FIFO in creation order, just as at registration.
     * A timed-out wait leaves the FIFO intact and cannot displace another wait.
     */
    private function restoreTimeouts(string $key): void
    {
        $position = 0;
        foreach ($this->state->pendingWaits[$key] as $pending) {
            if (
                $pending->deadline !== null
                && $pending->timeoutTaskId === null
                && !$this->hasEarlyEvent($key, $position)
            ) {
                $pending->arm($this->eventTimer($pending->name, $pending->deadline));
            }
            $position++;
        }
    }

    /** Awaiting an older result cannot rewind the workflow clock or its replay flag. */
    private function resumeAt(?TaskResolution $at): void
    {
        if ($at === null || $at->order <= $this->state->resumedThrough) {
            return;
        }
        $this->state->resumedThrough = $at->order;
        $current = $this->state->currentDateTime;
        if ($at->time !== null && ($current === null || $at->time > $current)) {
            $this->state->currentDateTime = $at->time;
        }
        $this->state->isReplaying = $at->replay;
    }

    /**
     * Independent leaves have one immutable history position. Visit them once in
     * that order, stopping at the first winner or failure without advancing losers.
     */
    private function resolveBatch(CompositeTask $root): bool
    {
        $ready = [];
        $waiting = [];
        foreach ($root->getChildren() as $child) {
            $transition = $this->transitionOf($child, -1, $waiting);
            if ($transition !== null) {
                $ready[$transition['order']] = [$child, $transition['apply']];
            }
        }
        ksort($ready);
        $cursor = -1;
        foreach ($ready as $cursor => [$child, $apply]) {
            $apply();
            if ($root instanceof WhenAnyTask || $child->isFailed()) {
                break;
            }
        }
        $root->evaluate($cursor);
        $this->resumeAt($root->getResolution());
        return $root->isCompleted();
    }

    /**
     * Whether history already records this sequence ID, in which case no action is emitted for it. The
     * recorded entry must match the expected kind and, when both are known, name; otherwise replay would
     * resolve the task from a different task's history event.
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
            throw $this->state->mismatch ??= new NonDeterministicWorkflowException(
                $taskId,
                $recorded['kind']->value,
                $recorded['name'],
                $kind->value,
                $kind === TaskKind::Timer && $recorded['kind'] !== $kind ? null : $name,
            );
        }

        return true;
    }

    /**
     * Allocate the next sequence ID for a task and queue its action unless history already records that ID.
     * Every awaited task receives its ID here in execution order, which replays depend on.
     *
     * The action closure runs lazily so derived identifiers (child instance IDs, task execution IDs) are not
     * computed for already-recorded calls.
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
    public function scheduleTask(
        string $name,
        mixed $input,
        ?RetryPolicy $retryPolicy = null,
        ?string $appId = null,
    ): Task {
        $taskId = $this->allocate(
            TaskKind::Activity,
            $name,
            fn(int $id): OrchestrationAction => new ScheduleTask($name, $input, $this->taskExecutionId($id), $appId),
        );

        if ($retryPolicy === null) {
            return new Task(taskId: $taskId, type: TaskKind::Activity, name: $name);
        }

        return new RetryingTask(
            $taskId,
            TaskKind::Activity,
            $name,
            $input,
            $retryPolicy,
            $this->getCurrentDateTime(),
            appId: $appId,
        );
    }

    /**
     * Derive the task execution ID for the activity call whose first attempt owns `$firstAttemptTaskId`.
     *
     * Because the ID identifies the logical call, every retry attempt passes the first attempt's sequence
     * ID, never its own. A value recorded by the sidecar on that attempt's `taskScheduled` event takes
     * precedence (matching durabletask-go). Otherwise the ID is derived deterministically from the instance
     * ID, execution ID, and sequence ID so replays match and continue-as-new generations remain distinct.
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
        ?RetryPolicy $retryPolicy = null,
        ?string $appId = null,
    ): Task {
        $taskId = $this->allocate(
            TaskKind::ChildWorkflow,
            $name,
            fn(int $id): OrchestrationAction => new CreateChildWorkflow(
                $this->childInstanceId($id, $instanceId),
                $name,
                $input,
                appId: $appId,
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
            $appId,
        );
    }

    /**
     * Start a workflow that does not report back, and return its instance ID. When history already started it, the
     * recorded ID counts: after a rerun, this instance has another ID than the one that the new ID would be derived from.
     */
    public function startWorkflow(
        string $name,
        mixed $input,
        ?string $instanceId,
        ?\DateTimeImmutable $startAt,
        ?string $appId,
    ): string {
        if ($startAt !== null) {
            self::validateDeadline($startAt);
        }
        $taskId = $this->allocate(
            TaskKind::IndependentWorkflow,
            $name,
            fn(int $id): OrchestrationAction => new StartIndependentWorkflow(
                $this->derivedInstanceId('independent', $id, $instanceId),
                $name,
                $input,
                $startAt,
                $appId,
            ),
        );

        return $this->state->startedInstances[$taskId] ?? $this->derivedInstanceId('independent', $taskId, $instanceId);
    }

    /**
     * Derive the child workflow instance ID for `$taskId`: use `$explicit` when given, otherwise hash the
     * parent's instance ID, execution ID, and sequence ID.
     *
     * Continue-as-new resets sequence IDs under the same instance ID, so including the execution ID prevents
     * later generations from colliding with earlier children. Requests lacking an execution ID hash
     * `instanceId-taskId` instead, which cannot distinguish generations. Already-recorded children keep the ID from
     * history because this runs only for new actions.
     */
    private function childInstanceId(int $taskId, ?string $explicit): string
    {
        return $this->derivedInstanceId('child', $taskId, $explicit);
    }

    private function derivedInstanceId(string $prefix, int $taskId, ?string $explicit): string
    {
        if ($explicit !== null) {
            return $explicit;
        }

        $seed = $this->executionId === ''
            ? "{$this->instanceId}-{$taskId}"
            : implode("\0", [$this->instanceId, $this->executionId, $taskId]);

        return $prefix . '-' . substr(hash('sha256', $seed), 0, 32);
    }

    /**
     * A timer that fires at `$fireAt`; a time in the past fires on the next turn.
     */
    public function createTimerAt(\DateTimeImmutable $fireAt): Task
    {
        self::validateDeadline($fireAt);
        $taskId = $this->allocate(
            TaskKind::Timer,
            'createTimer',
            static fn(): OrchestrationAction => new CreateTimer($fireAt),
        );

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

        $deadline = null;
        $key = ReplayState::eventKey($eventName);
        $timer = null;
        if ($timeoutSeconds !== null) {
            $deadline = self::after($this->getCurrentDateTime(), $timeoutSeconds);
            self::validateDeadline($deadline);
            if (!$this->hasEarlyEvent($key, count($this->state->pendingWaits[$key] ?? []))) {
                $timer = $this->eventTimer($eventName, $deadline);
            }
        }
        $wait = new EventWaitTask($eventName, $timer, $deadline);
        $this->state->pendingWaits[$key][spl_object_id($wait)] = $wait;
        return $wait;
    }

    public static function after(\DateTimeImmutable $now, int|float $seconds): \DateTimeImmutable
    {
        if (
            !is_finite((float) $seconds)
            || abs($seconds) > (self::MAX_TIMESTAMP_SECONDS - self::MIN_TIMESTAMP_SECONDS)
        ) {
            throw new \InvalidArgumentException('Invalid timer delay');
        }
        // Large microsecond counts overflow the relative date parser.
        $whole = (int) $seconds;
        $fraction = (int) round(($seconds - $whole) * 1_000_000);
        return $now->modify(sprintf('%+d seconds %+d microseconds', $whole, $fraction));
    }

    private static function validateDeadline(\DateTimeImmutable $fireAt): void
    {
        if (
            $fireAt->getTimestamp() < self::MIN_TIMESTAMP_SECONDS
            || $fireAt->getTimestamp() > self::MAX_TIMESTAMP_SECONDS
        ) {
            throw new \InvalidArgumentException('Deadline outside the supported timer range');
        }
    }

    private function eventTimer(string $eventName, \DateTimeImmutable $deadline): int
    {
        return $this->allocate(
            TaskKind::Timer,
            'externalEvent:' . ReplayState::eventKey($eventName),
            static fn(): OrchestrationAction => new CreateEventTimeout($deadline, $eventName),
        );
    }

    /**
     * Whether an unconsumed event is already present in history when the orchestrator reaches the wait,
     * eliminating the need for a timeout timer. Earlier pending waits for the same event each claim one
     * buffered event, whether timed or untimed.
     *
     * Relying on history order alone keeps this decision consistent across the initial run and replays,
     * regardless of delivery markers. On the initial run, nothing is recorded at the wait's sequence ID
     * yet, so the wait is early if an unclaimed event exists. On replay, the candidate event is early only
     * if it precedes whatever history recorded at that ID (the wait's own timer, or a later task if the wait
     * was early) and everything after it: a postponed continue-as-new leaves the wait's timer out of history.
     */
    private function hasEarlyEvent(string $key, int $claimed): bool
    {
        $candidate = $this->state->receivedEvents[$key][$claimed] ?? null;
        if ($candidate === null) {
            return false;
        }

        return array_all(
            $this->state->scheduled,
            fn(array $recorded, int $id): bool => (
                $id < $this->state->nextTaskId
                || $candidate['at']->order < $recorded['order']
            ),
        );
    }

    /**
     * A patch is taken where the workflow gets for the first time. A replay takes it only when history recorded it: the
     * code that ran back then did not have the patch otherwise.
     *
     * @internal called by {@see WorkflowContext::isPatched()}
     */
    public function isPatched(string $patch): bool
    {
        if ($this->version !== null) {
            throw new \LogicException(
                'isPatched() does not work in a workflow with named versions, because Dapr forgets the version of an '
                . 'instance once it records a patch. Add another version instead.',
            );
        }

        return $this->state->patches[$patch] ??=
            !$this->state->isReplaying || in_array($patch, $this->state->recordedPatches, true);
    }

    /**
     * The code that the last {@see execute()} call ran. A terminated workflow does not run, so its history answers.
     */
    public function version(): WorkflowVersion
    {
        return new WorkflowVersion(
            $this->version,
            $this->state->isTerminated
                ? $this->state->recordedPatches
                : array_map(strval(...), array_keys($this->state->patches, true, true)),
        );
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
