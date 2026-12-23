<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\History\ChildWorkflowCreated;
use Dapr\Workflow\Internal\History\Completed;
use Dapr\Workflow\Internal\History\EventRaised;
use Dapr\Workflow\Internal\History\ExecutionResumed;
use Dapr\Workflow\Internal\History\ExecutionSuspended;
use Dapr\Workflow\Internal\History\ExecutionTerminated;
use Dapr\Workflow\Internal\History\Failed;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\History\IndependentWorkflowStarted;
use Dapr\Workflow\Internal\History\TaskScheduled;
use Dapr\Workflow\Internal\History\TimerCreated;
use Dapr\Workflow\Internal\History\WorkflowStarted;
use Dapr\Workflow\Internal\Task\EventWaitTask;
use Dapr\Workflow\Internal\Task\TaskResolution;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\TaskKind;

/**
 * Snapshot of a single `OrchestrationExecutor::execute()` call: the recorded history and current replay position.
 * Allocated fresh per call so executions never leak state into subsequent turns.
 *
 * `apply()` folds history events in order; the executor updates the replay cursor fields (sequence IDs, pending
 * actions, clock, status) from the resulting state.
 *
 * @internal
 */
// @mago-expect lint:too-many-properties — the full state of one replay
final class ReplayState
{
    /** @var array<int, array{kind: TaskKind, name: ?string, order: int, taskExecutionId: ?string}> Recorded history entry and position per scheduled sequence ID */
    public private(set) array $scheduled = [];

    /** @var array<int, array{value: mixed, at: TaskResolution}> */
    public private(set) array $completedTaskResults = [];

    /** @var array<int, array{failure: FailureDetails, at: TaskResolution}> */
    public private(set) array $completedTaskFailures = [];

    /**
     * Unconsumed events, FIFO per {@see eventKey()}.
     *
     * @var array<string, list<array{value: mixed, at: TaskResolution, event: HistoryEvent}>>
     */
    public array $receivedEvents = [];

    /** @var array<int, string> Instance IDs of the independent workflows that history started, by sequence ID */
    public private(set) array $startedInstances = [];

    public private(set) OrchestrationPhase $phase = OrchestrationPhase::Active;

    public bool $isSuspended {
        get => $this->phase === OrchestrationPhase::Suspended;
    }

    public bool $isTerminated {
        get => $this->phase === OrchestrationPhase::Terminated;
    }
    public private(set) mixed $terminationOutput = null;

    /** @var array<string, array<int, EventWaitTask>> Pending waits in creation order, grouped by event name. */
    public array $pendingWaits = [];

    /** @var array<int, OrchestrationAction> By sequence ID */
    public array $pendingActions = [];

    /** @var ?ContinueAsNew The workflow's request to restart; the first one stands, even if user code swallows the exception */
    public private(set) ?ContinueAsNew $continuation = null;

    public mixed $customStatus = null;
    public bool $isReplaying = false;
    public ?\DateTimeImmutable $currentDateTime = null;
    public int $resumedThrough = -1;
    public ?NonDeterministicWorkflowException $mismatch = null;

    /** @var list<string> Patches taken in earlier turns, in the order the workflow reached them */
    public private(set) array $recordedPatches = [];

    /** @var array<string, bool> Whether the workflow takes each patch it has asked for in this turn */
    public array $patches = [];

    public int $nextTaskId = 1;
    public int $randomIdSequence = 0;

    /** @var list<HistoryEvent> Events received while suspended, applied on resume */
    private array $suspendedEvents = [];

    private ?\DateTimeImmutable $turnTime = null;
    private int $nextHistoryOrder = 0;

    /**
     * Fold one history event into the state.
     */
    // @mago-expect lint:halstead — one arm per history event type
    public function apply(HistoryEvent $event, bool $replay): void
    {
        $data = $event->data;

        if ($data instanceof WorkflowStarted) {
            $this->recordedPatches = [...$this->recordedPatches, ...$data->patches];
        }
        if ($data instanceof WorkflowStarted && $event->timestamp !== null) {
            $this->turnTime = $event->timestamp;
            return;
        }

        if ($this->isSuspended && !$data instanceof ExecutionResumed && !$data instanceof ExecutionTerminated) {
            // Arrival order is not history order: the event takes its place when the orchestration resumes.
            $this->suspendedEvents[] = $event;
            return;
        }

        $at = new TaskResolution(
            time: $this->turnTime ?? $event->timestamp,
            replay: $replay,
            order: $this->nextHistoryOrder++,
        );

        match (true) {
            $data instanceof TaskScheduled => $this->recordScheduled(
                $data->taskId,
                TaskKind::Activity,
                $data->name,
                $at,
                $data->taskExecutionId,
            ),
            $data instanceof ChildWorkflowCreated => $this->recordScheduled(
                $data->taskId,
                TaskKind::ChildWorkflow,
                $data->name,
                $at,
            ),
            $data instanceof IndependentWorkflowStarted => $this->recordStarted($data, $at),
            $data instanceof TimerCreated => $this->recordScheduled($data->taskId, TaskKind::Timer, $data->origin, $at),
            $data instanceof Completed => $this->completedTaskResults[$data->taskId] = [
                'value' => $data->result,
                'at' => $at,
            ],
            $data instanceof Failed => $this->completedTaskFailures[$data->taskId] = [
                'failure' => $data->failure,
                'at' => $at,
            ],
            $data instanceof EventRaised => $this->receivedEvents[self::eventKey($data->name)][] = [
                'value' => $data->data,
                'at' => $at,
                'event' => $event,
            ],
            $data instanceof ExecutionSuspended => $this->suspend(),
            $data instanceof ExecutionResumed => $this->resume($replay),
            $data instanceof ExecutionTerminated => $this->terminate($data->output),
            default => null, // `Unrecognized`, and a `WorkflowStarted` without a timestamp: only their place in the order counts
        };
    }

    /**
     * The time of the workflow; the clock of the system only for a history without any timestamp.
     */
    public function now(): \DateTimeImmutable
    {
        return $this->currentDateTime ??= new \DateTimeImmutable('now');
    }

    /**
     * Event names match case-insensitively, matching the sidecar's rule for cancelling a wait's timeout.
     */
    public static function eventKey(string $name): string
    {
        return mb_strtolower($name, 'UTF-8');
    }

    /**
     * @return list<HistoryEvent> in the order they arrived
     */
    public function unconsumedEvents(): array
    {
        $events = array_merge(...array_values($this->receivedEvents));
        usort($events, static fn(array $a, array $b): int => $a['at']->order <=> $b['at']->order);

        return array_column($events, 'event');
    }

    /**
     * History comes from the sidecar, so out-of-phase lifecycle events (e.g., a suspend after termination or a resume
     * when not suspended) are ignored rather than failing the orchestration.
     */
    public function continueAsNew(mixed $newInput): void
    {
        $this->continuation ??= new ContinueAsNew($newInput);
    }

    private function suspend(): void
    {
        if ($this->phase === OrchestrationPhase::Active) {
            $this->phase = OrchestrationPhase::Suspended;
        }
    }

    private function terminate(mixed $output): void
    {
        $this->phase = OrchestrationPhase::Terminated;
        $this->terminationOutput = $output;
        // The orchestration is finished; discard events that arrived while it was suspended.
        $this->suspendedEvents = [];
    }

    /**
     * @param bool $replay whether an earlier turn has resumed already. The workflow has not seen the buffered events
     *                     otherwise, even if they arrived in an earlier turn.
     */
    private function resume(bool $replay): void
    {
        if ($this->phase !== OrchestrationPhase::Suspended) {
            return;
        }

        $this->phase = OrchestrationPhase::Active;
        $buffered = $this->suspendedEvents;
        $this->suspendedEvents = [];
        foreach ($buffered as $event) {
            $this->apply($event, $replay);
        }
    }

    private function recordStarted(IndependentWorkflowStarted $started, TaskResolution $at): void
    {
        $this->startedInstances[$started->taskId] = $started->instanceId;
        // The event does not name the workflow
        $this->recordScheduled($started->taskId, TaskKind::IndependentWorkflow, '', $at);
    }

    /**
     * Record the history entry and position for a sequence ID. Older timers lack an origin; unnamed activities
     * and child workflows match by kind alone. For activities, the task execution ID is preserved for any non-empty
     * string (including `"0"`).
     */
    private function recordScheduled(
        int $taskId,
        TaskKind $kind,
        string $name,
        TaskResolution $at,
        string $taskExecutionId = '',
    ): void {
        $this->scheduled[$taskId] = [
            'kind' => $kind,
            'name' => $name === '' ? null : $name,
            'order' => $at->order,
            'taskExecutionId' => $taskExecutionId === '' ? null : $taskExecutionId,
        ];
    }
}
