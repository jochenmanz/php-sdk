<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Helpers\Internal\Hydrator;

/**
 * Context provided to activity functions during execution.
 */
final readonly class ActivityContext
{
    /**
     * @param list<PropagatedHistory> $propagatedHistory
     */
    // @mago-expect lint:excessive-parameter-list — what the protocol says about a call
    public function __construct(
        private string $activityName,
        private string $instanceId,
        private int $taskId,
        private mixed $input = null,
        private string $taskExecutionId = '',
        private array $propagatedHistory = [],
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
     * @internal the sequence ID of this attempt; applications need {@see getTaskExecutionId()}
     */
    public function getTaskId(): int
    {
        return $this->taskId;
    }

    /**
     * Get the task execution ID: an idempotency key for the activity's side effects.
     *
     * The ID identifies a single activity call across redeliveries and retries (while the task ID changes per
     * attempt). Returns an empty string when the request omits it.
     */
    public function getTaskExecutionId(): string
    {
        return $this->taskExecutionId;
    }

    /**
     * What the workflow that called this activity has recorded, if it shared that with `propagateHistory`.
     *
     * @return list<PropagatedHistory> the calling workflow last, after those that called it
     */
    public function getPropagatedHistory(): array
    {
        return $this->propagatedHistory;
    }

    /**
     * Get the input passed to this activity.
     *
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))
     *
     * @throws \InvalidArgumentException when the input does not fit `$as`
     */
    public function getInput(string $as = 'mixed'): mixed
    {
        return Hydrator::hydrate($as, $this->input);
    }
}
