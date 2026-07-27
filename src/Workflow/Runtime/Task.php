<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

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
