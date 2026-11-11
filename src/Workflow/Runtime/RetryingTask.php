<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * A task that runs a retry chain: attempt, retry timer, next attempt, until an attempt succeeds
 * or the policy gives up.
 *
 * It is one leaf for the executor, which advances the chain through its transitions in history
 * order. Its `taskId` is the sequence ID of the first attempt, the chain's identity. The ID of
 * the attempt or timer currently in flight changes as the chain advances.
 */
final class RetryingTask extends Task
{
    private int $attempt = 1;
    private int $attemptTaskId;
    private ?int $timerTaskId = null;

    /**
     * @param \DateTimeImmutable $startedAt Orchestration time when the call was made
     * @param ?string $instanceId Child workflows only: the explicit instance ID, reused by every attempt
     * @param ?string $version Child workflows only
     */
    // @mago-expect lint:excessive-parameter-list — the chain's immutable inputs, set once at the call
    public function __construct(
        int $firstAttemptTaskId,
        string $type,
        string $name,
        public readonly mixed $input,
        public readonly RetryPolicy $policy,
        public readonly \DateTimeImmutable $startedAt,
        public readonly ?string $instanceId = null,
        public readonly ?string $version = null,
    ) {
        parent::__construct($firstAttemptTaskId, $type, $name);
        $this->attemptTaskId = $firstAttemptTaskId;
    }

    /** One-based number of the attempt in flight, or of the last one once the task is resolved. */
    public function attempt(): int
    {
        return $this->attempt;
    }

    public function attemptTaskId(): int
    {
        return $this->attemptTaskId;
    }

    /** Sequence ID of the retry timer, or null while an attempt is in flight. */
    public function timerTaskId(): ?int
    {
        return $this->timerTaskId;
    }

    public function waitForTimer(int $timerTaskId): void
    {
        $this->timerTaskId = $timerTaskId;
    }

    public function startNextAttempt(int $attemptTaskId): void
    {
        ++$this->attempt;
        $this->attemptTaskId = $attemptTaskId;
        $this->timerTaskId = null;
    }
}
