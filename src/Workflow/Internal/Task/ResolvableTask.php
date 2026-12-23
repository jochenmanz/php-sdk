<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\Task;
use Dapr\Workflow\TaskKind;

/**
 * A task that the replay resolves from history. Activities, child workflows and timers that need nothing more are of
 * this class; the other kinds extend it.
 *
 * @internal
 */
// @mago-expect lint:too-many-methods — two transitions and one reader per part of the outcome
class ResolvableTask implements Task
{
    /** Null while the task is pending. */
    private TaskSucceeded|TaskFailed|null $outcome = null;

    public readonly string $type;

    public function __construct(
        public readonly int $taskId,
        public readonly TaskKind $kind,
        public readonly string $name,
    ) {
        $this->type = $kind->value;
    }

    /**
     * Resolve the task with a value.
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
                'The task has no result yet: yield it from the orchestrator first.',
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

    #[\Override]
    public function getFailureType(): ?string
    {
        return $this->outcome instanceof TaskFailed ? $this->outcome->type : null;
    }

    #[\Override]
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
