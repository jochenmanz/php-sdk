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
    /** @var array<int, array{kind: string, name: ?string}> What history recorded at each scheduled sequence ID */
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

    /** @var list<array> Events received while suspended, applied on resume */
    private array $suspendedEvents = [];

    private mixed $customStatus = null;
    private bool $isReplaying = false;
    private bool $isSuspended = false;
    private ?array $terminatedWith = null;
    private int $nextTaskId = 1;
    private int $nextHistoryOrder = 0;
    private int $historyTurn = 0;
    private bool $sawTurnStart = false;
    private int $startTurn = 0;
    private int $logicalTurn = 0;
    private int $randomIdSequence = 0;
    private ?\DateTimeImmutable $currentDateTime = null;
    private ?\DateTimeImmutable $turnTime = null;

    public function __construct(
        private readonly string $instanceId,
    ) {}

    /**
     * Execute an orchestrator with history replay.
     *
     * @param callable $orchestrator The workflow function
     * @param mixed    $input        Workflow input
     * @param array    $pastEvents   History events to replay
     * @param array    $newEvents    New events to process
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
        if ($pastEvents !== []) {
            // New events are a later sidecar delivery, even when the history carries no turn markers.
            $this->historyTurn++;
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
        $this->logicalTurn = $this->startTurn;
        $context = new WorkflowContext($this->instanceId, $this);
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
        $this->historyTurn = 0;
        $this->sawTurnStart = false;
        $this->startTurn = 0;
        $this->logicalTurn = 0;
        $this->randomIdSequence = 0;
        $this->turnTime = null;
    }

    /**
     * Fold one history event into the replay state.
     */
    private function applyEvent(array $event, bool $replay): void
    {
        $type = $event['type'] ?? '';
        $timestamp = $event['timestamp'] ?? null;

        if ($type === 'workflowStarted') {
            $this->startTurn();
        }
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
            turn: $this->historyTurn,
        );

        switch ($type) {
            case 'executionStarted':
                $this->startTurn = $this->historyTurn;
                break;

            case 'taskScheduled':
                $this->recordScheduled($event, 'activity');
                break;

            case 'childWorkflowInstanceCreated':
                $this->recordScheduled($event, 'childWorkflow');
                break;

            case 'timerCreated':
                $this->recordScheduled($event, 'timer');
                break;

            case 'taskCompleted':
            case 'timerFired':
            case 'childWorkflowInstanceCompleted':
                $this->completedTaskResults[$event['taskId']] = ['value' => $event['result'] ?? null, 'at' => $at];
                break;

            case 'taskFailed':
            case 'childWorkflowInstanceFailed':
                $this->completedTaskFailures[$event['taskId']] = [
                    'failure' => FailureDetails::fromHistory($event['failureDetails'] ?? []),
                    'at' => $at,
                ];
                break;

            case 'eventRaised':
                $this->receivedEvents[$event['eventName']][] = ['value' => $event['data'] ?? null, 'at' => $at];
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
        $generator = $orchestrator($context, $input);

        if (!$generator instanceof \Generator) {
            return [true, $generator];
        }

        // send()/throw() advance the generator themselves, so foreach would skip yields
        while ($generator->valid()) {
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
            $order = $leaf->getResolution()?->order ?? -1;

            return $order > $cursor ? ['order' => $order, 'apply' => static function (): void {}] : null;
        }

        if ($leaf->type === 'event') {
            return $this->eventTransition($leaf, $waitingForEvent);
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

        $event = isset($waitingForEvent[$wait->name]) ? null : $this->receivedEvents[$wait->name][0] ?? null;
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
                'apply' => static fn() => $wait->fail($exception::class, $exception->getMessage(), $exception, $timeout['at']),
            ];
        }

        return $next;
    }

    /**
     * Resume orchestrator time, replay flag and logical turn at the history event that resolved a task.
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
        $this->logicalTurn = max($this->logicalTurn, $at->turn);
    }

    /**
     * Count one more sidecar delivery. The first marker opens the turn the history is already in.
     */
    private function startTurn(): void
    {
        if ($this->sawTurnStart) {
            $this->historyTurn++;
        }
        $this->sawTurnStart = true;
    }

    /**
     * Remember what history recorded at a sequence ID. Timers of every origin are one kind and
     * carry no name; an activity or child workflow without a name matches on kind only.
     */
    private function recordScheduled(array $event, string $kind): void
    {
        $this->scheduled[$event['taskId']] = [
            'kind' => $kind,
            'name' => $kind === 'timer' ? null : ((string) ($event['name'] ?? '') ?: null),
        ];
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
     * Schedule a task (activity call).
     */
    public function scheduleTask(string $name, mixed $input): Task
    {
        $taskId = $this->nextTaskId++;

        if (!$this->isRecorded($taskId, 'activity', $name)) {
            $this->pendingActions[$taskId] = [
                'type' => 'scheduleTask',
                'taskId' => $taskId,
                'name' => $name,
                'input' => $input,
            ];
        }

        return new Task(taskId: $taskId, type: 'activity', name: $name);
    }

    public function scheduleChildWorkflow(
        string $name,
        mixed $input,
        ?string $instanceId = null,
        ?string $version = null,
    ): Task {
        $taskId = $this->nextTaskId++;

        if (!$this->isRecorded($taskId, 'childWorkflow', $name)) {
            $instanceId ??= 'child-' . substr(hash('sha256', "{$this->instanceId}-{$taskId}"), 0, 32);
            $this->pendingActions[$taskId] = [
                'type' => 'createChildWorkflow',
                'taskId' => $taskId,
                'instanceId' => $instanceId,
                'name' => $name,
                'input' => $input,
                'version' => $version,
            ];
        }

        return new Task(taskId: $taskId, type: 'childWorkflow', name: $name);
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
     * The decision rests on the turn: an event counts when it was delivered in or before the turn
     * that resumed the orchestrator, because that is all the first execution could see. Events from
     * later turns are in the folded history on every later replay and must not change the
     * decision, and neither may the tasks that now occupy the following sequence IDs.
     */
    private function hasEarlyEvent(string $eventName): bool
    {
        $available = 0;
        foreach ($this->receivedEvents[$eventName] ?? [] as $event) {
            if ($event['at']->turn > $this->logicalTurn) {
                break;
            }
            $available++;
        }

        $claimed = count(array_filter(
            $this->earlyEventWaits,
            static fn(Task $wait): bool => $wait->name === $eventName && !$wait->isCompleted(),
        ));

        return ($this->receivedEvents[$eventName] ?? []) !== [] && !array_key_exists($this->nextTaskId, $this->scheduled);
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
        $events = array_merge($pastEvents, $newEvents);
        foreach ($events as $event) {
            if (($event['type'] ?? '') !== 'executionStarted' || ($event['scheduledTime'] ?? null) === null) {
                continue;
            }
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
