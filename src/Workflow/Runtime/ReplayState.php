<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Workflow\Runtime\Action\ContinueAsNew;
use Dapr\Workflow\Runtime\Action\OrchestrationAction;
use Dapr\Workflow\Runtime\History\ChildWorkflowCreated;
use Dapr\Workflow\Runtime\History\Completed;
use Dapr\Workflow\Runtime\History\EventRaised;
use Dapr\Workflow\Runtime\History\ExecutionResumed;
use Dapr\Workflow\Runtime\History\ExecutionSuspended;
use Dapr\Workflow\Runtime\History\ExecutionTerminated;
use Dapr\Workflow\Runtime\History\Failed;
use Dapr\Workflow\Runtime\History\HistoryEvent;
use Dapr\Workflow\Runtime\History\TaskScheduled;
use Dapr\Workflow\Runtime\History\TimerCreated;
use Dapr\Workflow\Runtime\History\WorkflowStarted;

/**
 * Everything one `OrchestrationExecutor::execute()` call knows: what history recorded, and where the replay of the
 * orchestrator has got to. The executor allocates a new one per call, so an execution never inherits anything from
 * the one before it.
 *
 * `apply()` folds a history event in, in history order; the executor reads the result and moves the replay fields
 * (sequence IDs, pending actions, clock, status) itself.
 *
 * @internal
 */
// @mago-expect lint:too-many-properties — the full state of one replay
final class ReplayState
{
    /** @var array<int, array{kind: TaskKind, name: ?string, order: int, taskExecutionId: ?string}> What history recorded at each scheduled sequence ID, and its position */
    public private(set) array $scheduled = [];

    /** @var array<int, array{value: mixed, at: TaskResolution}> */
    public private(set) array $completedTaskResults = [];

    /** @var array<int, array{failure: FailureDetails, at: TaskResolution}> */
    public private(set) array $completedTaskFailures = [];

    /**
     * Events that no wait has consumed yet, first in, first out per {@see eventKey()}.
     *
     * @var array<string, list<array{value: mixed, at: TaskResolution, event: HistoryEvent}>>
     */
    public array $receivedEvents = [];

    public private(set) OrchestrationPhase $phase = OrchestrationPhase::Active;

    public bool $isSuspended {
        get => $this->phase === OrchestrationPhase::Suspended;
    }

    public bool $isTerminated {
        get => $this->phase === OrchestrationPhase::Terminated;
    }
    public private(set) mixed $terminationOutput = null;

    /** @var list<Task> Event waits that skipped their timeout timer because the event was already there */
    public array $earlyEventWaits = [];

    /** @var array<int, OrchestrationAction> By sequence ID */
    public array $pendingActions = [];

    /** @var ?ContinueAsNew The workflow's request to restart; the first one stands, even if user code swallows the exception */
    public private(set) ?ContinueAsNew $continuation = null;

    public mixed $customStatus = null;
    public bool $isReplaying = false;
    public ?\DateTimeImmutable $currentDateTime = null;
    public int $nextTaskId = 1;
    public int $randomIdSequence = 0;

    /** @var list<array{0: HistoryEvent, 1: bool}> Events received while suspended, applied on resume */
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

        if ($data instanceof WorkflowStarted && $event->timestamp !== null) {
            $this->turnTime = $event->timestamp;
            return;
        }

        if ($this->isSuspended && !$data instanceof ExecutionResumed && !$data instanceof ExecutionTerminated) {
            // Arrival order is not history order: the event takes its place when the orchestration resumes.
            $this->suspendedEvents[] = [$event, $replay];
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
            $data instanceof TimerCreated => $this->recordScheduled($data->taskId, TaskKind::Timer, '', $at),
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
            $data instanceof ExecutionResumed => $this->resume(),
            $data instanceof ExecutionTerminated => $this->terminate($data->output),
            default => null, // `Unrecognized`, and a `WorkflowStarted` without a timestamp: only their place in the order counts
        };
    }

    /**
     * Event names match in any case, as they do for the sidecar: it cancels a wait's timeout by the same rule.
     */
    public static function eventKey(string $name): string
    {
        return mb_strtolower($name);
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
     * History is sidecar data, so lifecycle events that make no sense in the current phase (a suspend after the
     * termination, a resume that was never suspended) are ignored instead of failing the orchestration.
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
        // The orchestration is over: whatever arrived while it was suspended never applies.
        $this->suspendedEvents = [];
    }

    private function resume(): void
    {
        if ($this->phase !== OrchestrationPhase::Suspended) {
            return;
        }

        $this->phase = OrchestrationPhase::Active;
        $buffered = $this->suspendedEvents;
        $this->suspendedEvents = [];
        foreach ($buffered as [$bufferedEvent, $bufferedReplay]) {
            $this->apply($bufferedEvent, $bufferedReplay);
        }
    }

    /**
     * Remember what history recorded at a sequence ID, and where. Timers of every origin are one kind and carry
     * no name; an activity or child workflow without a name matches on kind only. An activity also keeps the task
     * execution ID the sidecar recorded for it, if any. Only an empty string counts as none; every other value,
     * "0" included, is preserved.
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
