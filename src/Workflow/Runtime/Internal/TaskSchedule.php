<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Internal;

use Closure;
use Dapr\Workflow\Runtime\Action\OrchestrationAction;
use Dapr\Workflow\Runtime\Action\PostponeContinueAsNew;
use Dapr\Workflow\Runtime\Action\StartIndependentWorkflow;
use Dapr\Workflow\Runtime\NonDeterministicWorkflowException;
use Dapr\Workflow\Runtime\ReplayState;
use Dapr\Workflow\Runtime\TaskKind;

/**
 * Numbers the tasks of a workflow, and queues an action for each one that history does not have yet.
 *
 * The numbers (sequence IDs) and everything derived from them have to be the same on every replay.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — small rules that all numbers must follow together
final readonly class TaskSchedule
{
    /**
     * @param string $executionId keeps the IDs of continue-as-new generations apart
     */
    public function __construct(
        private ReplayState $state,
        private string $instanceId,
        private string $executionId,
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
    public function allocate(TaskKind $kind, ?string $name, Closure $action): int
    {
        $taskId = $this->state->nextTaskId++;
        if (!$this->isRecorded($taskId, $kind, $name)) {
            $this->state->pendingActions[$taskId] = $action($taskId);
        }

        return $taskId;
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
     * @throws NonDeterministicWorkflowException when history holds tasks that this run did not reach before it ended
     */
    public function assertNothingLeftInHistory(): void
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
     * @return array<int, OrchestrationAction>
     */
    public function pendingStarts(): array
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
    public function freeTaskId(): int
    {
        do {
            $id = $this->state->nextTaskId++;
        } while (
            array_key_exists($id, $this->state->scheduled) || array_key_exists($id, $this->state->completedTaskResults)
        );

        return $id;
    }

    /**
     * Derive the task execution ID for the activity call whose first attempt owns `$firstAttemptTaskId`.
     *
     * Because the ID identifies the logical call, every retry attempt passes the first attempt's sequence
     * ID, never its own. A value recorded by the sidecar on that attempt's `taskScheduled` event takes
     * precedence (matching durabletask-go). Otherwise the ID is derived deterministically from the instance
     * ID, execution ID, and sequence ID so replays match and continue-as-new generations remain distinct.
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
     * Derive the child workflow instance ID for `$taskId`: use `$explicit` when given, otherwise hash the
     * parent's instance ID, execution ID, and sequence ID.
     *
     * Continue-as-new resets sequence IDs under the same instance ID, so including the execution ID prevents
     * later generations from colliding with earlier children. Requests lacking an execution ID hash
     * `instanceId-taskId` instead, which cannot distinguish generations. Already-recorded children keep the ID from
     * history because this runs only for new actions.
     */
    public function childInstanceId(int $taskId, ?string $explicit): string
    {
        return $this->derivedInstanceId('child', $taskId, $explicit);
    }

    public function derivedInstanceId(string $prefix, int $taskId, ?string $explicit): string
    {
        if ($explicit !== null) {
            return $explicit;
        }

        $seed = $this->executionId === ''
            ? "{$this->instanceId}-{$taskId}"
            : implode("\0", [$this->instanceId, $this->executionId, $taskId]);

        return $prefix . '-' . substr(hash('sha256', $seed), 0, 32);
    }
}
