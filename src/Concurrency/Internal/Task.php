<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Concurrency\Context;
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

    /**
     * A task for the closure, in a fiber that starts by applying the context of the fiber that created the group.
     */
    public static function spawn(\Closure $closure, Context $context, Group $group, int|string $key): self
    {
        $fiber = new Fiber(static function () use ($context, $closure): mixed {
            $context->apply();

            return $closure();
        });

        return new self($fiber, $group, $key);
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

    public function suspendedOn(): PromiseInterface|Group|null
    {
        return $this->suspendedOn;
    }

    /**
     * NotStarted or Suspended, to Running: called right before the fiber starts or resumes. When cancellation was
     * asked for while the task was suspended, this is the moment to deliver it: the returned exception is thrown into
     * the fiber instead of resuming it.
     */
    public function wake(): ?TaskCancelled
    {
        if ($this->phase !== TaskPhase::NotStarted && $this->phase !== TaskPhase::Suspended) {
            throw IllegalStateTransition::of($this, $this->phase, 'wake');
        }
        $this->phase = TaskPhase::Running;
        $this->suspendedOn = null;
        if ($this->cancellation !== Cancellation::Requested) {
            return null;
        }
        $this->cancellation = Cancellation::Delivered;

        return new TaskCancelled();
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

    /**
     * Starts or resumes the fiber, or throws {@see TaskCancelled} into it when cancellation is due, until it suspends
     * or ends.
     *
     * @return \Throwable|null what the fiber threw, if it did
     */
    public function drive(): ?\Throwable
    {
        $started = $this->phase !== TaskPhase::NotStarted;
        $cancelled = $this->wake();
        try {
            match (true) {
                $cancelled !== null => $this->fiber->throw($cancelled),
                $started => $this->fiber->resume(),
                default => $this->fiber->start(),
            };
        } catch (\Throwable $failure) {
            return $failure;
        }

        return null;
    }

    /** Marks the task cancelled, once, and says what the runner has to do about it. */
    public function requestCancellation(): CancelStep
    {
        if ($this->isFinished() || $this->cancellation !== Cancellation::None) {
            return CancelStep::Nothing;
        }
        $this->cancellation = Cancellation::Requested;

        return match (true) {
            $this->phase === TaskPhase::NotStarted => CancelStep::DropUnstarted,
            $this->suspendedOn instanceof Group => CancelStep::UnwindDescendants,
            $this->suspendedOn instanceof PromiseInterface => CancelStep::AbortCall,
            default => CancelStep::Nothing, // running: Task::suspendOn() throws at its next wait
        };
    }

    public function finish(): void
    {
        $this->phase = TaskPhase::Finished;
        $this->suspendedOn = null;
    }
}
