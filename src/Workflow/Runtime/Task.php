<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Handle for a pending task in the workflow: an activity, child workflow, timer, event wait or
 * a whenAll/whenAny composite.
 *
 * Once the executor resolves a task, the outcome stays on the handle. Yielding the same task
 * again returns the same value or throws the same exception instance, and schedules or consumes
 * nothing.
 */
class Task
{
    private mixed $result = null;
    private bool $completed = false;
    private bool $failed = false;
    private ?\Throwable $exception = null;
    private ?string $failureType = null;
    private ?string $failureMessage = null;
    private ?TaskResolution $resolution = null;

    public function __construct(
        public readonly int $taskId,
        public readonly string $type,
        public readonly string $name,
    ) {}

    /**
     * Resolve the task with a value. Called by the executor.
     */
    public function complete(mixed $result, ?TaskResolution $at = null): void
    {
        $this->result = $result;
        $this->completed = true;
        $this->resolution = $at;
    }

    /**
     * Resolve the task as failed. Without an exception, getResult() throws a RuntimeException
     * with the message `"<type>: <message>"`. Called by the executor.
     */
    public function fail(string $type, string $message, ?\Throwable $exception = null, ?TaskResolution $at = null): void
    {
        $this->exception = $exception ?? new \RuntimeException($type . ': ' . $message);
        $this->failureType = $type;
        $this->failureMessage = $message;
        $this->failed = true;
        $this->completed = true;
        $this->resolution = $at;
    }

    /**
     * Whether the task has a result or a failure.
     */
    public function isCompleted(): bool
    {
        return $this->completed;
    }

    public function isFailed(): bool
    {
        return $this->failed;
    }

    /**
     * The task's value, or the task's exception when it failed.
     *
     * @throws \LogicException When the task is not resolved yet
     * @throws \Throwable The failure of a failed task, usually TaskFailedException
     */
    public function getResult(): mixed
    {
        if (!$this->completed) {
            throw new \LogicException('The task has no result yet: yield it from the orchestrator first.');
        }
        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->result;
    }

    /**
     * The exception of a failed task, or null.
     */
    public function getException(): ?\Throwable
    {
        return $this->exception;
    }

    public function getFailureType(): ?string
    {
        return $this->failureType;
    }

    public function getFailureMessage(): ?string
    {
        return $this->failureMessage;
    }

    /**
     * The history event that resolved the task, or null while pending and for a task that needed none.
     */
    public function getResolution(): ?TaskResolution
    {
        return $this->resolution;
    }
}
