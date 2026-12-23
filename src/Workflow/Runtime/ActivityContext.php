<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Context provided to activity functions during execution.
 */
class ActivityContext
{
    public function __construct(
        private readonly string $activityName,
        private readonly string $instanceId,
        private readonly int $taskId,
        private readonly mixed $input = null,
        private readonly string $taskExecutionId = '',
    ) {}

    /**
     * Get the activity name.
     */
    public function getActivityName(): string
    {
        return $this->activityName;
    }

    /**
     * Get the workflow instance ID that requested this activity.
     */
    public function getInstanceId(): string
    {
        return $this->instanceId;
    }

    /**
     * Get the task ID (for correlation).
     */
    public function getTaskId(): int
    {
        return $this->taskId;
    }

    /**
     * Get the task execution ID: an idempotency key for the activity's side effects.
     *
     * The ID belongs to one activity call. It is the same on every delivery of that call and on
     * all retry attempts of it, while the task ID differs per attempt. Returns an empty string for
     * a request that carries none.
     */
    public function getTaskExecutionId(): string
    {
        return $this->taskExecutionId;
    }

    /**
     * Get the input passed to this activity.
     */
    public function getInput(): mixed
    {
        return $this->input;
    }
}
