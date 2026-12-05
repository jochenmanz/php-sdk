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
    /** @var array<array-key, mixed> */
    private array $returned = [];

    public function add(Task $task): void
    {
        $this->tasks[$task->key] = $task;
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
        return array_all($this->tasks, static fn(Task $task): bool => $task->isFinished());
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
