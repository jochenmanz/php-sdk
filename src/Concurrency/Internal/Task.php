<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;
use Fiber;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * One closure of a group, running in its own fiber. The task guards its own transitions; the scheduler decides when
 * they happen.
 *
 * @internal
 */
final class Task
{
    private TaskPhase $phase = TaskPhase::NotStarted;
    private Cancellation $cancellation = Cancellation::None;
    /** Set exactly while the phase is {@see TaskPhase::Suspended}. */
    private PromiseInterface|Group|null $suspendedOn = null;

    public function __construct(
        public readonly Fiber $fiber,
        public readonly Group $group,
        public readonly int|string $key,
    ) {}

    public function phase(): TaskPhase
    {
        return $this->phase;
    }

    public function cancellation(): Cancellation
    {
        return $this->cancellation;
    }

    public function isFinished(): bool
    {
        return $this->phase === TaskPhase::Finished;
    }

    /** True when the scheduler can advance the task: it has not started, or what it waits on has settled. */
    public function isReady(): bool
    {
        return match ($this->phase) {
            TaskPhase::NotStarted => true,
            TaskPhase::Suspended => $this->suspendedOn instanceof Group
                ? $this->suspendedOn->isSettled()
                : $this->suspendedOn?->getState() !== PromiseInterface::PENDING,
            TaskPhase::Running, TaskPhase::Finished => false,
        };
    }

    /** The promise the task is suspended on, if it waits on one. */
    public function awaitedPromise(): ?PromiseInterface
    {
        return $this->suspendedOn instanceof PromiseInterface ? $this->suspendedOn : null;
    }

    /** The nested group the task is suspended on, if it waits on one. */
    public function joinedGroup(): ?Group
    {
        return $this->suspendedOn instanceof Group ? $this->suspendedOn : null;
    }

    /** NotStarted or Suspended, to Running: called right before the fiber starts or resumes. */
    public function wake(): void
    {
        if ($this->phase !== TaskPhase::NotStarted && $this->phase !== TaskPhase::Suspended) {
            throw IllegalStateTransition::of($this, $this->phase, 'wake');
        }
        $this->phase = TaskPhase::Running;
        $this->suspendedOn = null;
    }

    /**
     * Running to Suspended, called from inside the fiber right before it suspends.
     *
     * @throws TaskCancelled when cancellation was asked for while the task ran
     */
    public function suspendOn(PromiseInterface|Group $on): void
    {
        if ($this->phase !== TaskPhase::Running) {
            throw IllegalStateTransition::of($this, $this->phase, 'suspend');
        }
        if ($this->cancellation === Cancellation::Requested) {
            $this->cancellation = Cancellation::Delivered;
            throw new TaskCancelled();
        }
        $this->phase = TaskPhase::Suspended;
        $this->suspendedOn = $on;
    }

    /** Returns true when this call asked for the cancellation, false when it was already asked for. */
    public function requestCancellation(): bool
    {
        if ($this->cancellation !== Cancellation::None) {
            return false;
        }
        $this->cancellation = Cancellation::Requested;

        return true;
    }

    /** Called when the scheduler throws TaskCancelled into the suspended fiber. */
    public function deliverCancellation(): void
    {
        $this->cancellation = Cancellation::Delivered;
    }

    public function finish(): void
    {
        $this->phase = TaskPhase::Finished;
        $this->suspendedOn = null;
    }
}
