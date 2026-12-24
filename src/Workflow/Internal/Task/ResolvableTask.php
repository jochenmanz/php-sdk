<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Workflow\Internal\Replay\WorkflowFiber;
use Dapr\Workflow\Task;
use Dapr\Workflow\TaskKind;

/**
 * A task that the replay resolves from history. Activities, child workflows and timers that need nothing more are of
 * this class; the other kinds extend it.
 *
 * @internal
 *
 * @implements Task<mixed>
 */
// @mago-expect lint:too-many-methods — two transitions and one reader per part of the outcome
class ResolvableTask implements Task
{
    /** Null while the task is pending. */
    private TaskSucceeded|TaskFailed|null $outcome = null;

    /** What the workflow asked for: a class name or a raw type. */
    private string $resultType = 'mixed';

    /** Runs the workflow that has created this task and may wait for it. */
    private ?WorkflowFiber $fiber = null;

    /**
     * @param int $taskId sequence ID in the workflow's history, or -1 for a task that has none
     */
    public function __construct(
        public readonly int $taskId,
        public readonly TaskKind $kind,
        public readonly string $name,
    ) {}

    /**
     * Converts the result to `$type`. A result that does not fit fails the task when it arrives.
     */
    public function as(string $type): static
    {
        $this->resultType = $type;

        return $this;
    }

    public function in(WorkflowFiber $fiber): static
    {
        $this->fiber = $fiber;

        return $this;
    }

    /**
     * Whether the workflow that runs on this fiber has created the task.
     */
    public function belongsTo(WorkflowFiber $fiber): bool
    {
        return $this->fiber === $fiber;
    }

    #[\Override]
    public function await(): mixed
    {
        if ($this->fiber === null) {
            throw new \LogicException('Only a task of a WorkflowContext can be awaited.');
        }

        return $this->fiber->await($this) ? $this->getResult() : null;
    }

    /**
     * Resolve the task with a value.
     *
     * @throws IllegalStateTransition When the task is already resolved. Its first outcome stays.
     */
    public function complete(mixed $result, ?TaskResolution $at = null): void
    {
        try {
            $outcome = new TaskSucceeded(Hydrator::hydrate($this->resultType, $result), $at);
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable $mismatch) { // The class may throw anything. The workflow gets it where it waits.
            $outcome = new TaskFailed($mismatch, $mismatch::class, $mismatch->getMessage(), $at);
        }
        $this->resolve($outcome, 'complete');
    }

    /**
     * Resolve the task as failed. Without an exception, getResult() throws a RuntimeException
     * with the message `"<type>: <message>"`.
     *
     * @throws IllegalStateTransition When the task is already resolved. Its first outcome stays.
     */
    public function fail(string $type, string $message, ?\Throwable $exception = null, ?TaskResolution $at = null): void
    {
        $this->resolve(
            new TaskFailed($exception ?? new \RuntimeException($type . ': ' . $message), $type, $message, $at),
            'fail',
        );
    }

    private function resolve(TaskSucceeded|TaskFailed $outcome, string $trigger): void
    {
        if ($this->outcome !== null) {
            throw IllegalStateTransition::of($this, 'resolved', $trigger);
        }

        $this->outcome = $outcome;
    }

    #[\Override]
    public function isCompleted(): bool
    {
        return $this->outcome !== null;
    }

    #[\Override]
    public function isFailed(): bool
    {
        return $this->outcome instanceof TaskFailed;
    }

    #[\Override]
    public function getResult(): mixed
    {
        return match (true) {
            $this->outcome === null => throw new \LogicException(
                'The task has no result yet: call await() on it, or on a whenAll() or whenAny() that contains it.',
            ),
            $this->outcome instanceof TaskFailed => throw $this->outcome->exception,
            default => $this->outcome->value,
        };
    }

    #[\Override]
    public function getException(): ?\Throwable
    {
        return $this->outcome instanceof TaskFailed ? $this->outcome->exception : null;
    }

    public function getFailureType(): ?string
    {
        return $this->outcome instanceof TaskFailed ? $this->outcome->type : null;
    }

    public function getFailureMessage(): ?string
    {
        return $this->outcome instanceof TaskFailed ? $this->outcome->message : null;
    }

    /**
     * The history event that resolved the task, or null while pending and for a task that needed none.
     */
    public function getResolution(): ?TaskResolution
    {
        return $this->outcome?->resolution();
    }
}
