<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Closure;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\StartIndependentWorkflow;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\TaskKind;

/**
 * Numbers the tasks of a workflow, and queues an action for each one that history does not have yet.
 *
 * The numbers (sequence IDs) have to be the same on every replay.
 *
 * @internal
 */
final class TaskSchedule
{
    /** The sequence ID that the next task gets. */
    public private(set) int $nextTaskId = 1;

    /** @var array<int, OrchestrationAction> by sequence ID */
    public private(set) array $pendingActions = [];

    /** The first task that differed from history. It stands, even if the workflow swallows the exception. */
    public private(set) ?NonDeterministicWorkflowException $mismatch = null;

    public function __construct(
        private readonly RecordedHistory $history,
    ) {}

    /**
     * Allocate the next sequence ID for a task and queue its action unless history already records that ID.
     * Every awaited task receives its ID here in execution order, which replays depend on.
     *
     * The action closure runs lazily so derived identifiers (child instance IDs, task execution IDs) are not
     * computed for already-recorded calls.
     *
     * @param Closure(int): OrchestrationAction $action Receives the allocated ID
     *
     * @throws NonDeterministicWorkflowException When history holds another kind of task at the ID
     */
    public function allocate(TaskKind $kind, string $name, Closure $action): int
    {
        $taskId = $this->nextTaskId++;
        if (!$this->isRecorded($taskId, $kind, $name)) {
            $this->pendingActions[$taskId] = $action($taskId);
        }

        return $taskId;
    }

    /**
     * Whether history already records this sequence ID, in which case no action is emitted for it. The
     * recorded entry must match the expected kind and, when the sidecar recorded one, name; otherwise replay would
     * resolve the task from a different task's history event.
     *
     * @throws NonDeterministicWorkflowException
     */
    private function isRecorded(int $taskId, TaskKind $kind, string $name): bool
    {
        $recorded = $this->history->scheduled[$taskId]['event'] ?? null;
        if ($recorded === null) {
            return false;
        }

        $recordedKind = $recorded->kind();
        $recordedName = $recorded->recordedName();
        if ($recordedKind !== $kind || $recordedName !== null && $recordedName !== $name) {
            throw $this->mismatch ??= new NonDeterministicWorkflowException(
                $taskId,
                $recordedKind->value,
                $recordedName,
                $kind->value,
                $kind === TaskKind::Timer && $recordedKind !== $kind ? null : $name,
            );
        }

        return true;
    }

    /**
     * Queues the action that ends the workflow function.
     */
    public function finish(OrchestrationAction $action): void
    {
        $this->pendingActions[$this->nextTaskId++] = $action;
    }

    /**
     * @return array<int, OrchestrationAction>
     */
    public function pendingStarts(): array
    {
        return array_filter(
            $this->pendingActions,
            static fn(OrchestrationAction $action): bool => $action instanceof StartIndependentWorkflow,
        );
    }

    /**
     * The next sequence ID of which history knows nothing. Dapr may have kept a part of a turn that it repeats: the timer
     * of a postponed continue-as-new, or only that it has fired. The same ID again would be rejected, or never fire.
     */
    public function freeTaskId(): int
    {
        do {
            $id = $this->nextTaskId++;
        } while (array_key_exists($id, $this->history->scheduled) || array_key_exists($id, $this->history->results));

        return $id;
    }
}
