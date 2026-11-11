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

    /** @var array<int, array{value: mixed, time: ?\DateTimeImmutable, replay: bool, order: int}> */
    private array $completedTaskResults = [];

    /** @var array<int, array{errorType: string, errorMessage: string, time: ?\DateTimeImmutable, replay: bool, order: int}> */
    private array $completedTaskFailures = [];

    /** @var array<string, list<array{value: mixed, time: ?\DateTimeImmutable, replay: bool, order: int}>> FIFO per event name */
    private array $receivedEvents = [];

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
        $type = $event['type'] ?? '';
        $timestamp = $event['timestamp'] ?? null;

        if ($type === 'workflowStarted' && $timestamp instanceof \DateTimeImmutable) {
            $this->turnTime = $timestamp;
            return;
        }

        if ($this->isSuspended && !in_array($type, ['executionResumed', 'executionTerminated'], true)) {
            $this->suspendedEvents[] = [$event, $replay];
            return;
        }

        $order = $this->nextHistoryOrder++;
        $time = $this->turnTime ?? ($timestamp instanceof \DateTimeImmutable ? $timestamp : null);

        switch ($type) {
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
                $this->completedTaskResults[$event['taskId']] = [
                    'value' => $event['result'] ?? null,
                    'time' => $time,
                    'replay' => $replay,
                    'order' => $order,
                ];
                break;

            case 'taskFailed':
            case 'childWorkflowInstanceFailed':
                $failureDetails = $event['failureDetails'] ?? [];
                $this->completedTaskFailures[$event['taskId']] = [
                    'errorType' => $failureDetails['errorType'] ?? 'ActivityFailed',
                    'errorMessage' => $failureDetails['errorMessage'] ?? 'Activity failed',
                    'time' => $time,
                    'replay' => $replay,
                    'order' => $order,
                ];
                break;

            case 'eventRaised':
                $this->receivedEvents[$event['eventName']][] = [
                    'value' => $event['data'] ?? null,
                    'time' => $time,
                    'replay' => $replay,
                    'order' => $order,
                ];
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

            if ($task->type === 'event') {
                $events = $this->receivedEvents[$task->name] ?? [];
                $received = $events[0] ?? null;
                $timeout = $task->taskId >= 0 ? $this->completedTaskResults[$task->taskId] ?? null : null;

                if ($received !== null && ($timeout === null || $received['order'] < $timeout['order'])) {
                    array_shift($this->receivedEvents[$task->name]);
                    $this->advanceClock($received);
                    $generator->send($received['value']);
                    continue;
                }

                if ($timeout !== null) {
                    $this->advanceClock($timeout);
                    $generator->throw(new ExternalEventTimeoutException($task->name));
                    continue;
                }

                return [false, null];
            }

            if (isset($this->completedTaskFailures[$task->taskId])) {
                $failure = $this->completedTaskFailures[$task->taskId];
                $this->advanceClock($failure);
                $generator->throw(new \RuntimeException($failure['errorType'] . ': ' . $failure['errorMessage']));
                continue;
            }

            if (isset($this->completedTaskResults[$task->taskId])) {
                $completed = $this->completedTaskResults[$task->taskId];
                $this->advanceClock($completed);
                $generator->send($completed['value']);
                continue;
            }

            return [false, null];
        }

        return [true, $generator->getReturn()];
    }

    /**
     * Resume orchestrator time and replay flag at the turn the completion was delivered.
     *
     * @param array{time: ?\DateTimeImmutable, replay: bool} $completion
     */
    private function advanceClock(array $completion): void
    {
        if ($completion['time'] !== null) {
            $this->currentDateTime = $completion['time'];
        }
        $this->isReplaying = $completion['replay'];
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

        $taskId = $this->nextTaskId;
        if (($this->receivedEvents[$eventName] ?? []) !== [] && !array_key_exists($taskId, $this->scheduled)) {
            return new Task(taskId: -1, type: 'event', name: $eventName);
        }

        $this->nextTaskId++;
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
