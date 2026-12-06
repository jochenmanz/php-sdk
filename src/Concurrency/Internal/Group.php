<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;

/**
 * The tasks started by one `Concurrent::all()` call, their results and the failure that stopped them.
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
    /** @var list<\Closure(): void> */
    private array $onSettled = [];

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
     * @return bool true when this is the group's first failure, so its siblings must be cancelled
     */
    public function taskEnded(Task $task, ?\Throwable $failure): bool
    {
        --$this->remaining;
        if ($failure === null) {
            $this->returned[$task->key] = $task->fiber->getReturn();

            return false;
        }
        $causedByCancellation = $failure instanceof TaskCancelled && $task->cancellation() !== Cancellation::None;

        return !$causedByCancellation && $this->fail($failure);
    }

    /** Records the first failure and returns true; a later one is discarded and returns false. */
    private function fail(\Throwable $failure): bool
    {
        if ($this->phase === GroupPhase::Failed) {
            return false;
        }
        $this->phase = GroupPhase::Failed;
        $this->failure = $failure;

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
     * @return array<array-key, mixed> the results under the keys the tasks were added with, in that order
     */
    public function results(): array
    {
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
