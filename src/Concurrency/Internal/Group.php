<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;

/**
 * The tasks started by one `Concurrent::all()` or `Concurrent::race()` call, their results and what stopped them.
 *
 * @internal
 */
final class Group
{
    private GroupPhase $phase = GroupPhase::Running;
    private ?\Throwable $failure = null;
    /** @var array<array-key, Task> */
    private array $tasks = [];
    private int $remaining = 0;
    /** @var array<array-key, mixed> */
    private array $returned = [];
    private int|string|null $winnerKey = null;
    /** @var list<\Closure(): void> */
    private array $onSettled = [];

    public function __construct(
        private readonly GroupCompletion $completion = GroupCompletion::All,
    ) {}

    public function add(Task $task): void
    {
        $this->tasks[$task->key] = $task;
        ++$this->remaining;
    }

    /**
     * @return array<array-key, Task>
     */
    public function tasks(): array
    {
        return $this->tasks;
    }

    public function phase(): GroupPhase
    {
        return $this->phase;
    }

    /**
     * Records how a task ended. A failure that the group's own cancellation caused does not count.
     *
     * @return bool true when the group has to cancel the tasks still running: its first failure, or the first
     *              success of a race
     */
    public function taskEnded(Task $task, ?\Throwable $failure): bool
    {
        --$this->remaining;
        if ($failure === null) {
            $this->returned[$task->key] = $task->fiber->getReturn();

            if ($this->completion === GroupCompletion::First && $this->conclude(GroupPhase::Won)) {
                $this->winnerKey = $task->key;

                return true;
            }

            return false;
        }
        $causedByCancellation = $failure instanceof TaskCancelled && $task->cancellation() !== Cancellation::None;

        if ($causedByCancellation || !$this->conclude(GroupPhase::Failed)) {
            return false;
        }
        $this->failure = $failure;

        return true;
    }

    /** Moves from Running to the given phase and returns true; once a group has concluded, a later outcome is discarded. */
    private function conclude(GroupPhase $phase): bool
    {
        if ($this->phase !== GroupPhase::Running) {
            return false;
        }
        $this->phase = $phase;

        return true;
    }

    /** True once every task has ended, cleanup after a cancellation included. */
    public function isSettled(): bool
    {
        return $this->remaining === 0;
    }

    /**
     * Arranges for `$listener` to run once this group has settled (immediately if it already has).
     *
     * @param \Closure(): void $listener
     */
    public function onSettled(\Closure $listener): void
    {
        if ($this->isSettled()) {
            $listener();

            return;
        }
        $this->onSettled[] = $listener;
    }

    /**
     * Returns and clears all registered settlement listeners once the group has settled.
     *
     * @return list<\Closure(): void>
     */
    public function takeSettledListeners(): array
    {
        if ($this->onSettled === [] || !$this->isSettled()) {
            return [];
        }
        $listeners = $this->onSettled;
        $this->onSettled = [];

        return $listeners;
    }

    /** Drops registered settlement listeners once no caller is waiting on them. */
    public function clearSettledListeners(): void
    {
        $this->onSettled = [];
    }

    public function failure(): \Throwable
    {
        return $this->failure ?? throw IllegalStateTransition::of($this, $this->phase, 'read a failure');
    }

    /**
     * @return array<array-key, mixed> the results under the keys the tasks were added with, in that order; for a
     *                                 race only the winner's
     */
    public function results(): array
    {
        if ($this->phase === GroupPhase::Won && $this->winnerKey !== null) {
            return [$this->winnerKey => $this->returned[$this->winnerKey]];
        }
        if ($this->phase !== GroupPhase::Running) {
            throw IllegalStateTransition::of($this, $this->phase, 'read results');
        }
        $results = [];
        foreach ($this->tasks as $key => $_) {
            $results[$key] = $this->returned[$key];
        }

        return $results;
    }
}
