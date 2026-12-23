<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\Internal\Task\TaskFailed;
use Dapr\Workflow\Internal\Task\TaskResolution;
use Dapr\Workflow\Internal\Task\TaskSucceeded;

/**
 * Handle for a pending task in the workflow: an activity, child workflow, timer, event wait or
 * a whenAll/whenAny composite.
 *
 * Once the executor resolves a task, the outcome stays on the handle. Yielding the same task
 * again returns the same value or throws the same exception instance, and schedules or consumes
 * nothing.
 */
// @mago-expect lint:too-many-methods — the public handle: two transitions and one reader per part of the outcome
class Task
{
    /** Null while the task is pending. */
    private TaskSucceeded|TaskFailed|null $outcome = null;

    public readonly TaskKind $kind;

    /** The kind as the string orchestrator code reads, always `$kind->value`. */
    public readonly string $type;

    /**
     * @param TaskKind|string $type A kind, or the string of one
     * @throws \ValueError When the string names no kind
     */
    public function __construct(
        public readonly int $taskId,
        TaskKind|string $type,
        public readonly string $name,
    ) {
        $this->kind = $type instanceof TaskKind ? $type : TaskKind::from($type);
        $this->type = $this->kind->value;
    }

    /**
     * Resolve the task with a value.
     *
     * @internal called by the executor
     *
     * @throws IllegalStateTransition When the task is already resolved. Its first outcome stays.
     */
    public function complete(mixed $result, ?TaskResolution $at = null): void
    {
        $this->resolve(new TaskSucceeded($result, $at), 'complete');
    }

    /**
     * Resolve the task as failed. Without an exception, getResult() throws a RuntimeException
     * with the message `"<type>: <message>"`.
     *
     * @internal called by the executor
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

    /**
     * Whether the task has a result or a failure.
     */
    public function isCompleted(): bool
    {
        return $this->outcome !== null;
    }

    public function isFailed(): bool
    {
        return $this->outcome instanceof TaskFailed;
    }

    /**
     * The task's value, or the task's exception when it failed.
     *
     * @throws \LogicException When the task is not resolved yet
     * @throws \Throwable The failure of a failed task, usually TaskFailedException
     */
    public function getResult(): mixed
    {
        return match (true) {
            $this->outcome === null => throw new \LogicException(
                'The task has no result yet: yield it from the orchestrator first.',
            ),
            $this->outcome instanceof TaskFailed => throw $this->outcome->exception,
            default => $this->outcome->value,
        };
    }

    /**
     * The exception of a failed task, or null.
     */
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
     *
     * @internal
     */
    public function getResolution(): ?TaskResolution
    {
        return $this->outcome?->resolution();
    }
}
