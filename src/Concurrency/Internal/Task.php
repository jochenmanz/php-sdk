<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;
use Fiber;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * @internal
 */
final class Task
{
    private TaskPhase $phase = TaskPhase::NotStarted;
    private Cancellation $cancellation = Cancellation::None;
    private PromiseInterface|Group|null $suspendedOn = null;

    public function __construct(
        public readonly Fiber $fiber,
        public readonly Group $group,
        public readonly int|string $key,
    ) {}

    /**
     * @param list<array{FiberLocal<mixed>, mixed}> $context the fiber-local values that the task inherits
     */
    public static function spawn(\Closure $closure, array $context, Group $group, int|string $key): self
    {
        $fiber = new Fiber(static function () use ($context, $closure): mixed {
            FiberLocal::restoreAll($context);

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
     * Transitions from `NotStarted` or `Suspended` to `Running` immediately before starting or resuming the fiber.
     * If cancellation was requested while suspended, returns the exception to throw into the fiber instead of resuming.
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
     * A task that was cancelled while it was running still waits for a group: the caller has cancelled that group too, and
     * the cancellation arrives once it has settled.
     *
     * @throws TaskCancelled when cancellation was requested while the task was running, instead of waiting for a call
     */
    public function suspendOn(PromiseInterface|Group $on): void
    {
        if ($this->phase !== TaskPhase::Running) {
            throw IllegalStateTransition::of($this, $this->phase, 'suspend');
        }
        if ($this->cancellation === Cancellation::Requested && $on instanceof PromiseInterface) {
            $this->cancellation = Cancellation::Delivered;
            throw new TaskCancelled();
        }
        $this->phase = TaskPhase::Suspended;
        $this->suspendedOn = $on;
    }

    /**
     * @return \Throwable|null uncaught exception thrown by the fiber, if any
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
            default => CancelStep::Nothing,
        };
    }

    public function finish(): void
    {
        $this->phase = TaskPhase::Finished;
        $this->suspendedOn = null;
    }
}
