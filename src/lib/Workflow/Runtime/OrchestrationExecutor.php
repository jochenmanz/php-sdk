<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Orchestrator executor that implements the event-sourcing replay pattern.
 *
 * This class manages the execution of workflow orchestrators by replaying
 * history events and processing new events. It uses PHP generators for
 * pausable execution.
 */
class OrchestrationExecutor
{
    /** @var array<int, Task> Pending tasks (keyed by task ID) */
    private array $pendingTasks = [];

    /** @var array<int, array{type: string, name: string, input: mixed}> Pending actions */
    private array $pendingActions = [];

    /** @var array<string, Task> Pending events (keyed by event name) */
    private array $pendingEvents = [];

    private mixed $customStatus = null;
    private bool $isReplaying = false;
    private int $nextTaskId = 1;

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
        $context = new WorkflowContext($this->instanceId);

        // Replay past events
        $this->isReplaying = true;
        foreach ($pastEvents as $event) {
            $this->processEvent($context, $event, $orchestrator, $input);
        }

        // Process new events
        $this->isReplaying = false;
        foreach ($newEvents as $event) {
            $this->processEvent($context, $event, $orchestrator, $input);
        }

        // Collect actions
        $actions = array_values($this->pendingActions);

        return new OrchestrationResult(
            actions: $actions,
            customStatus: $this->customStatus,
        );
    }

    /**
     * Process a history event.
     */
    private function processEvent(WorkflowContext $context, array $event, callable $orchestrator, mixed $input): void
    {
        $eventType = $event['type'] ?? '';

        switch ($eventType) {
            case 'executionStarted':
                // New orchestration started
                $this->executeOrchestrator($context, $orchestrator, $input);
                break;

            case 'taskScheduled':
                // Activity scheduled (confirms scheduling)
                $taskId = $event['taskId'];
                $name = $event['name'];
                $this->pendingActions[$taskId] = [
                    'type' => 'scheduleTask',
                    'name' => $name,
                    'input' => $event['input'] ?? null,
                ];
                break;

            case 'taskCompleted':
                // Activity completed
                $taskId = $event['taskId'];
                $result = $event['result'];
                if (isset($this->pendingTasks[$taskId])) {
                    $this->pendingTasks[$taskId]->complete($result);
                    $this->resumeGenerator($context, $orchestrator, $input);
                }
                break;

            case 'taskFailed':
                // Activity failed
                $taskId = $event['taskId'];
                $failureDetails = $event['failureDetails'] ?? [];
                if (isset($this->pendingTasks[$taskId])) {
                    $this->pendingTasks[$taskId]->fail(
                        $failureDetails['errorType'] ?? 'ActivityFailed',
                        $failureDetails['errorMessage'] ?? 'Activity failed',
                    );
                    $this->resumeGenerator($context, $orchestrator, $input);
                }
                break;

            case 'timerCreated':
                // Timer created
                $taskId = $event['taskId'];
                $fireAt = $event['fireAt'];
                $this->pendingActions[$taskId] = [
                    'type' => 'createTimer',
                    'fireAt' => $fireAt,
                ];
                break;

            case 'timerFired':
                // Timer fired
                $taskId = $event['taskId'];
                if (isset($this->pendingTasks[$taskId])) {
                    $this->pendingTasks[$taskId]->complete(null);
                    $this->resumeGenerator($context, $orchestrator, $input);
                }
                break;

            case 'eventRaised':
                // External event received
                $eventName = $event['eventName'];
                $eventData = $event['data'] ?? null;
                if (isset($this->pendingEvents[$eventName])) {
                    $this->pendingEvents[$eventName]->complete($eventData);
                    $this->resumeGenerator($context, $orchestrator, $input);
                }
                break;

            case 'executionCompleted':
                // Orchestration completed
                break;

            case 'executionTerminated':
                // Orchestration terminated
                break;

            case 'executionSuspended':
                // Orchestration suspended
                break;

            case 'executionResumed':
                // Orchestration resumed
                break;
        }
    }

    /**
     * Execute the orchestrator generator.
     */
    private function executeOrchestrator(WorkflowContext $context, callable $orchestrator, mixed $input): void
    {
        $generator = $orchestrator($context, $input);

        if ($generator instanceof \Generator) {
            $this->resumeGenerator($context, $orchestrator, $input);
        }
    }

    /**
     * Resume the generator to process pending tasks.
     */
    private function resumeGenerator(WorkflowContext $context, callable $orchestrator, mixed $input): void
    {
        // This is simplified - in a real implementation, you'd need to
        // maintain generator state across replays
        $generator = $orchestrator($context, $input);

        if ($generator instanceof \Generator) {
            foreach ($generator as $key => $task) {
                if ($task instanceof Task && $task->isCompleted()) {
                    $generator->send($task->getResult());
                } elseif ($task instanceof Task && $task->isFailed()) {
                    $generator->throw(
                        new \RuntimeException($task->getFailureType() . ': ' . $task->getFailureMessage()),
                    );
                } else {
                    // Task is still pending, stop execution
                    break;
                }
            }
        }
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
        $this->pendingActions[$taskId] = [
            'type' => 'scheduleTask',
            'name' => $name,
            'input' => $input,
        ];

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
        $this->pendingActions[$taskId] = [
            'type' => 'createTimer',
            'fireAt' => $fireAt,
        ];

        return $task;
    }

    /**
     * Wait for an external event.
     */
    public function waitForEvent(string $eventName, int $timeout = 0): Task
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
     * Get pending actions.
     *
     * @return array<int, array{type: string, name: string, input: mixed}>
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
        /** @var array<int, array{type: string, name: string, input: mixed}> */
        public readonly array $actions = [],
        public readonly mixed $customStatus = null,
    ) {}
}
