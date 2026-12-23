<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Workflow\ContinueAsNewException;
use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\FailOrchestration;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\PostponeContinueAsNew;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Action\StartIndependentWorkflow;
use Dapr\Workflow\Internal\Action\TerminateOrchestration;
use Dapr\Workflow\Internal\History\ExecutionStarted;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\History\WorkflowStarted;
use Dapr\Workflow\Internal\Task\RetryingTask;
use Dapr\Workflow\Internal\Worker\WorkflowVersion;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\Task;
use Dapr\Workflow\TaskKind;
use Dapr\Workflow\WorkflowContext;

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
// @mago-expect lint:cyclomatic-complexity — a turn can end in many ways
// @mago-expect lint:kan-defect — follows from cyclomatic complexity
// @mago-expect lint:too-many-methods — one per thing that a workflow can ask for
class OrchestrationExecutor
{
    private Replay $replay;

    private ReplayState $state {
        get => $this->replay->state;
    }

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
        $this->replay = new Replay($instanceId, $executionId);
    }

    /**
     * Execute an orchestrator with history replay. Each call allocates a fresh `Replay`, so no state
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
        $this->replay = new Replay($this->instanceId, $this->executionId);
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

        return $this->result($completed, $output);
    }

    /**
     * What the turn asks of Dapr after the workflow function has paused or ended.
     */
    // @mago-expect lint:no-boolean-flag-parameter — whether the function has ended, as {@see run()} returned it
    private function result(bool $completed, mixed $output): OrchestrationResult
    {
        // A suspended workflow emits no actions; its next turn after resume produces the same result.
        if ($this->state->isSuspended) {
            return new OrchestrationResult(customStatus: $this->state->customStatus);
        }

        if ($this->state->mismatch !== null) {
            throw $this->state->mismatch;
        }
        if ($completed || $this->state->continuation !== null) {
            $this->replay->schedule->assertNothingLeftInHistory();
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
     * Continue-as-new discards scheduled actions and custom status, and carries unconsumed events forward. Workflows
     * started in this turn have to be saved first, so the workflow then continues in the next turn.
     */
    private function continuing(ContinueAsNew $continuation): OrchestrationResult
    {
        $starts = $this->replay->schedule->pendingStarts();
        if ($starts === []) {
            return new OrchestrationResult(actions: [0 => $continuation->carrying($this->state->unconsumedEvents())]);
        }
        $starts[$this->replay->schedule->freeTaskId()] = new PostponeContinueAsNew($this->getCurrentDateTime());

        return new OrchestrationResult(actions: $starts, customStatus: $this->state->customStatus);
    }

    /**
     * The answer for a workflow that failed. The workflows it has started before still start: it already has their IDs.
     */
    public function failed(\Throwable $failure): OrchestrationResult
    {
        // After a mismatch nobody knows what the workflow meant to start.
        $starts = $failure instanceof NonDeterministicWorkflowException ? [] : $this->replay->schedule->pendingStarts();

        return new OrchestrationResult(
            actions: $starts
            + [
                $starts === [] ? 0 : $this->replay->schedule->freeTaskId() =>
                    new FailOrchestration(FailureDetails::fromThrowable($failure)),
            ],
        );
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
            if (!$task->isCompleted() && !$this->replay->resolver->resolve($task)) {
                // PHP runs finally when a suspended generator is released. Discard actions
                // and errors from that forced unwind, including PHP's ban on yielding there.
                $turn = $this->replay;
                $this->replay = new Replay($this->instanceId, $this->executionId);
                try {
                    unset($generator);
                } catch (TaskCancelled $cancelled) {
                    throw $cancelled;
                } catch (\Throwable) {
                    // A genuine failure will surface when replay reaches the logical exit.
                    return [false, null];
                } finally {
                    $this->replay = $turn;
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
        $taskId = $this->replay->schedule->allocate(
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
     * @see TaskSchedule::taskExecutionId()
     */
    public function taskExecutionId(int $firstAttemptTaskId): string
    {
        return $this->replay->schedule->taskExecutionId($firstAttemptTaskId);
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
        $taskId = $this->replay->schedule->allocate(
            TaskKind::ChildWorkflow,
            $name,
            fn(int $id): OrchestrationAction => new CreateChildWorkflow(
                $this->replay->schedule->childInstanceId($id, $instanceId),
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
            TimerRange::assertContains($startAt);
        }
        $taskId = $this->replay->schedule->allocate(
            TaskKind::IndependentWorkflow,
            $name,
            fn(int $id): OrchestrationAction => new StartIndependentWorkflow(
                $this->replay->schedule->derivedInstanceId('independent', $id, $instanceId),
                $name,
                $input,
                $startAt,
                $appId,
            ),
        );

        return (
            $this->state->startedInstances[$taskId] ?? $this->replay->schedule->derivedInstanceId(
                'independent',
                $taskId,
                $instanceId,
            )
        );
    }

    /**
     * A timer that fires at `$fireAt`; a time in the past fires on the next turn.
     */
    public function createTimerAt(\DateTimeImmutable $fireAt): Task
    {
        TimerRange::assertContains($fireAt);
        $taskId = $this->replay->schedule->allocate(
            TaskKind::Timer,
            'createTimer',
            static fn(): OrchestrationAction => new CreateTimer($fireAt),
        );

        return new Task(taskId: $taskId, type: TaskKind::Timer, name: 'timer');
    }

    /**
     * Wait for an external event, optionally scheduling a timer to bound the wait.
     */
    public function waitForEvent(string $eventName, ?int $timeoutSeconds = null): Task
    {
        return $this->replay->events->waitForEvent($eventName, $timeoutSeconds);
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
        return $this->state->now();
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
