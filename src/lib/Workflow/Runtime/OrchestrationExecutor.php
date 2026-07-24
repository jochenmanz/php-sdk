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
class OrchestrationExecutor
{
    /** @var array<int, Task> Pending tasks (keyed by task ID) */
    private array $pendingTasks = [];

    /** @var array<int, array{type: string, taskId: int, name?: string, input?: mixed, fireAt?: string}> Pending actions keyed by task ID */
    private array $pendingActions = [];

    /** @var array<string, Task> Pending events (keyed by event name) */
    private array $pendingEvents = [];

    /** @var array<int, mixed> Completed task results (keyed by task ID) */
    private array $completedTaskResults = [];

    /** @var array<int, array{errorType: string, errorMessage: string}> Completed task failures (keyed by task ID) */
    private array $completedTaskFailures = [];

    /** @var array<string, mixed> Completed event results (keyed by event name) */
    private array $completedEventResults = [];

    private mixed $customStatus = null;
    private bool $isReplaying = false;
    private int $nextTaskId = 1;
    private ?\DateTimeImmutable $scheduledTime = null;
    private ?\DateTimeImmutable $currentDateTime = null;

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
     * @return OrchestrationResult Execution result
     */
    public function execute(
        callable $orchestrator,
        mixed $input,
        array $pastEvents = [],
        array $newEvents = [],
    ): OrchestrationResult {
        // Extract scheduled time from history for deterministic time tracking.
        $this->scheduledTime = $this->extractScheduledTime($pastEvents, $newEvents);
        $this->currentDateTime = $this->scheduledTime ?? new \DateTimeImmutable('now');

        // Phase 1: Replay past events to rebuild completed task state
        $this->isReplaying = true;
        foreach ($pastEvents as $event) {
            $this->replayEvent($event);
        }
        $this->isReplaying = false;

        // Phase 2: Process new events to update completed task state
        foreach ($newEvents as $event) {
            $this->replayEvent($event);
        }

        // Phase 3: Re-execute the orchestrator with all known completed state.
        // Reset task counter so the generator produces deterministic task IDs.
        $this->nextTaskId = 1;
        $this->pendingTasks = [];
        $this->pendingEvents = [];
        $this->pendingActions = [];

        // Mark as replaying if we have past events (orchestrator is being re-executed)
        $this->isReplaying = count($pastEvents) > 0;

        $context = new WorkflowContext($this->instanceId, $this);
        $generatorCompleted = $this->executeOrchestrator($context, $orchestrator, $input);

        // Clear replaying flag after orchestrator execution
        $this->isReplaying = false;

        // If the generator finished with no pending actions, the orchestrator completed.
        if ($generatorCompleted && $this->pendingActions === []) {
            $this->pendingActions[0] = [
                'type' => 'completeOrchestration',
                'status' => 'completed',
                'result' => null,
            ];
        }

        return new OrchestrationResult(
            actions: $this->pendingActions,
            customStatus: $this->customStatus,
        );
    }

    /**
     * Replay a history event to rebuild state without executing the orchestrator.
     */
    private function replayEvent(array $event): void
    {
        $eventType = $event['type'] ?? '';

        switch ($eventType) {
            case 'executionStarted':
                if (isset($event['scheduledTime'])) {
                    try {
                        $this->currentDateTime = new \DateTimeImmutable($event['scheduledTime']);
                    } catch (\Throwable) {
                        // Keep existing time
                    }
                }
                break;

            case 'taskScheduled':
                $taskId = $event['taskId'];
                $this->completedTaskResults[$taskId] = null;
                break;

            case 'taskCompleted':
                $taskId = $event['taskId'];
                $this->completedTaskResults[$taskId] = $event['result'];
                $this->nextTaskId = max($this->nextTaskId, $taskId + 1);
                break;

            case 'taskFailed':
                $taskId = $event['taskId'];
                $failureDetails = $event['failureDetails'] ?? [];
                $this->completedTaskFailures[$taskId] = [
                    'errorType' => $failureDetails['errorType'] ?? 'ActivityFailed',
                    'errorMessage' => $failureDetails['errorMessage'] ?? 'Activity failed',
                ];
                $this->nextTaskId = max($this->nextTaskId, $taskId + 1);
                break;

            case 'timerCreated':
                $taskId = $event['taskId'];
                $this->completedTaskResults[$taskId] = null;
                $this->nextTaskId = max($this->nextTaskId, $taskId + 1);
                break;

            case 'timerFired':
                $taskId = $event['taskId'];
                $this->completedTaskResults[$taskId] = null;
                $this->nextTaskId = max($this->nextTaskId, $taskId + 1);
                break;

            case 'eventRaised':
                $eventName = $event['eventName'];
                $this->completedEventResults[$eventName] = $event['data'] ?? null;
                break;

            case 'executionCompleted':
            case 'executionTerminated':
            case 'executionSuspended':
            case 'executionResumed':
                break;
        }
    }

    /**
     * Execute the orchestrator generator, resolving completed tasks inline.
     *
     * @return bool True if the generator completed (no more pending tasks)
     */
    private function executeOrchestrator(WorkflowContext $context, callable $orchestrator, mixed $input): bool
    {
        $generator = $orchestrator($context, $input);

        if (!$generator instanceof \Generator) {
            return true;
        }

        return $this->drainGenerator($generator);
    }

    /**
     * Advance a generator, resolving completed tasks and stopping at pending ones.
     *
     * @return bool True if the generator completed (no more pending tasks)
     */
    private function drainGenerator(\Generator $generator): bool
    {
        foreach ($generator as $key => $task) {
            if (!($task instanceof Task)) {
                continue;
            }

            $taskId = $task->taskId;

            // Check if this task was completed during replay
            if (isset($this->completedTaskFailures[$taskId])) {
                $failure = $this->completedTaskFailures[$taskId];
                $generator->throw(
                    new \RuntimeException($failure['errorType'] . ': ' . $failure['errorMessage']),
                );
                continue;
            }

            if (array_key_exists($taskId, $this->completedTaskResults)) {
                $generator->send($this->completedTaskResults[$taskId]);
                continue;
            }

            // Check if this task was completed via an event
            if ($task->type === 'event' && isset($this->completedEventResults[$task->name])) {
                $generator->send($this->completedEventResults[$task->name]);
                continue;
            }

            // Task is still pending - stop execution
            return false;
        }

        return true;
    }

    /**
     * Schedule a task (activity call).
     */
    public function scheduleTask(string $name, mixed $input): Task
    {
        $taskId = $this->nextTaskId++;

        $task = new Task(
            taskId: $taskId,
            type: 'activity',
            name: $name,
        );

        $this->pendingTasks[$taskId] = $task;

        // Only add to pending actions if this task is not already completed
        if (!isset($this->completedTaskResults[$taskId]) && !isset($this->completedTaskFailures[$taskId])) {
            $this->pendingActions[$taskId] = [
                'type' => 'scheduleTask',
                'taskId' => $taskId,
                'name' => $name,
                'input' => $input,
            ];
        }

        return $task;
    }

    /**
     * Create a timer.
     */
    public function createTimer(int $seconds): Task
    {
        $taskId = $this->nextTaskId++;
        $fireAt = new \DateTimeImmutable('+' . $seconds . ' seconds')->format('c');

        $task = new Task(
            taskId: $taskId,
            type: 'timer',
            name: 'timer',
        );

        $this->pendingTasks[$taskId] = $task;

        // Only add to pending actions if this timer is not already completed
        if (!isset($this->completedTaskResults[$taskId]) && !isset($this->completedTaskFailures[$taskId])) {
            $this->pendingActions[$taskId] = [
                'type' => 'createTimer',
                'taskId' => $taskId,
                'fireAt' => $fireAt,
            ];
        }

        return $task;
    }

    /**
     * Wait for an external event.
     */
    public function waitForEvent(string $eventName): Task
    {
        $task = new Task(
            taskId: $this->nextTaskId++,
            type: 'event',
            name: $eventName,
        );

        $this->pendingEvents[$eventName] = $task;

        return $task;
    }

    /**
     * Set the custom status.
     */
    public function setCustomStatus(mixed $status): void
    {
        $this->customStatus = $status;
    }

    /**
     * Get the custom status.
     */
    public function getCustomStatus(): mixed
    {
        return $this->customStatus;
    }

    /**
     * Check if the executor is replaying.
     */
    public function isReplaying(): bool
    {
        return $this->isReplaying;
    }

    /**
     * Get the current deterministic datetime for the orchestrator.
     *
     * Returns the scheduled time of the workflow start event during replay,
     * or the current time during initial execution. This is deterministic
     * across replays because the sidecar provides the same scheduled time.
     */
    public function getCurrentDateTime(): \DateTimeImmutable
    {
        return $this->currentDateTime ?? new \DateTimeImmutable('now');
    }

    /**
     * Generate a deterministic random ID based on instance and task IDs.
     *
     * @param string $purpose A label for the random ID (e.g., 'correlation')
     */
    public function getRandomId(string $purpose = ''): string
    {
        return hash('sha256', $this->instanceId . '-' . $purpose . '-' . $this->nextTaskId);
    }

    /**
     * Extract the scheduled time from execution history events.
     */
    private function extractScheduledTime(array $pastEvents, array $newEvents): ?\DateTimeImmutable
    {
        foreach (array_merge($pastEvents, $newEvents) as $event) {
            if (($event['type'] ?? '') === 'executionStarted' && isset($event['scheduledTime'])) {
                $time = $event['scheduledTime'];
                if ($time instanceof \DateTimeImmutable) {
                    return $time;
                }
                try {
                    return new \DateTimeImmutable($time);
                } catch (\Throwable) {
                    // Fall through
                }
            }
        }
        return null;
    }

    /**
     * Get pending actions.
     *
     * @return array<int, array{type: string, taskId: int, ...}>
     */
    public function getPendingActions(): array
    {
        return $this->pendingActions;
    }

    /**
     * Clear pending actions after they've been sent to the sidecar.
     */
    public function clearPendingActions(): void
    {
        $this->pendingActions = [];
    }
}

/**
 * Represents a pending task in the workflow.
 */
class Task
{
    private mixed $result = null;
    private bool $completed = false;
    private bool $failed = false;
    private null|string $failureType = null;
    private null|string $failureMessage = null;

    public function __construct(
        public readonly int $taskId,
        public readonly string $type,
        public readonly string $name,
    ) {}

    public function complete(mixed $result): void
    {
        $this->result = $result;
        $this->completed = true;
    }

    public function fail(string $type, string $message): void
    {
        $this->failureType = $type;
        $this->failureMessage = $message;
        $this->failed = true;
    }

    public function isCompleted(): bool
    {
        return $this->completed;
    }

    public function isFailed(): bool
    {
        return $this->failed;
    }

    public function getResult(): mixed
    {
        return $this->result;
    }

    public function getFailureType(): null|string
    {
        return $this->failureType;
    }

    public function getFailureMessage(): null|string
    {
        return $this->failureMessage;
    }
}

/**
 * Result of orchestration execution.
 */
class OrchestrationResult
{
    public function __construct(
        /** @var array<int, array{type: string, taskId: int, ...}> */
        public readonly array $actions = [],
        public readonly mixed $customStatus = null,
    ) {}
}
