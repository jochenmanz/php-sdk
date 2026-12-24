<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\HistoryPropagation;
use Dapr\Workflow\Internal\Worker\JsonPayload;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\TaskKind;

/**
 * A task that runs a retry chain: attempt, retry timer, next attempt, until an attempt succeeds
 * or the policy gives up.
 *
 * It is one leaf for the executor, which advances the chain through its transitions in history
 * order. Its `taskId` is the sequence ID of the first attempt, the chain's identity. The ID of
 * the attempt or timer currently in flight changes as the chain advances.
 *
 * The chain is either waiting for an attempt or for the timer between two attempts, and it resolves only while an
 * attempt is in flight. The executor decides which move comes next; the chain refuses the moves it cannot make.
 *
 * @internal
 */
final class RetryingTask extends ResolvableTask
{
    private AttemptInFlight|RetryTimerInFlight $position;

    /** The input of every attempt, as it was at the call. */
    public readonly mixed $input;

    /**
     * @param \DateTimeImmutable $startedAt Orchestration time when the call was made
     * @param ?string $instanceId Child workflows only: the explicit instance ID, reused by every attempt
     */
    // @mago-expect lint:excessive-parameter-list — the chain's immutable inputs, set once at the call
    public function __construct(
        int $firstAttemptTaskId,
        TaskKind $kind,
        string $name,
        mixed $input,
        public readonly RetryPolicy $policy,
        public readonly \DateTimeImmutable $startedAt,
        public readonly ?string $instanceId = null,
        public readonly ?string $appId = null,
        public readonly ?HistoryPropagation $propagation = null,
    ) {
        parent::__construct($firstAttemptTaskId, $kind, $name);
        if ($kind !== TaskKind::Activity && $kind !== TaskKind::ChildWorkflow) {
            throw new \InvalidArgumentException(
                'Only activities and child workflows retry, not ' . $this->kind->value . '.',
            );
        }
        $this->input = JsonPayload::snapshot($input);
        $this->position = new AttemptInFlight(1, $firstAttemptTaskId);
    }

    /** One-based number of the attempt in flight, or of the last one once the task is resolved. */
    public function attempt(): int
    {
        return $this->position->attempt;
    }

    public function attemptTaskId(): int
    {
        return $this->position instanceof AttemptInFlight ? $this->position->taskId : $this->position->attemptTaskId;
    }

    /** Sequence ID of the retry timer, or null while an attempt is in flight. */
    public function timerTaskId(): ?int
    {
        return $this->position instanceof RetryTimerInFlight ? $this->position->timerTaskId : null;
    }

    /**
     * @throws IllegalStateTransition When the chain is not waiting for an attempt, which includes a resolved chain
     */
    public function waitForTimer(int $timerTaskId): void
    {
        if (!$this->position instanceof AttemptInFlight || $this->isCompleted()) {
            throw IllegalStateTransition::of($this, $this->describePosition(), 'waitForTimer');
        }

        $this->position = new RetryTimerInFlight($this->position->attempt, $this->position->taskId, $timerTaskId);
    }

    /**
     * @throws IllegalStateTransition When the chain is not waiting for its retry timer
     */
    public function startNextAttempt(int $attemptTaskId): void
    {
        if (!$this->position instanceof RetryTimerInFlight || $this->isCompleted()) {
            throw IllegalStateTransition::of($this, $this->describePosition(), 'startNextAttempt');
        }

        $this->position = new AttemptInFlight($this->position->attempt + 1, $attemptTaskId);
    }

    #[\Override]
    public function complete(mixed $result, ?TaskResolution $at = null): void
    {
        $this->assertAttemptInFlight('complete');
        parent::complete($result, $at);
    }

    #[\Override]
    public function fail(string $type, string $message, ?\Throwable $exception = null, ?TaskResolution $at = null): void
    {
        $this->assertAttemptInFlight('fail');
        parent::fail($type, $message, $exception, $at);
    }

    private function assertAttemptInFlight(string $trigger): void
    {
        if ($this->position instanceof RetryTimerInFlight) {
            throw IllegalStateTransition::of($this, $this->describePosition(), $trigger);
        }
    }

    private function describePosition(): string
    {
        return match (true) {
            $this->isCompleted() => 'resolved',
            $this->position instanceof RetryTimerInFlight => 'awaiting its retry timer',
            default => 'awaiting an attempt',
        };
    }
}
