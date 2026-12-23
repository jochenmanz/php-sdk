<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;

/**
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
     * Records a task's outcome. Exceptions caused by the group's own cancellation are ignored.
     *
     * @return bool true if the group must cancel remaining tasks (its first failure, or a race's first success)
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

    private function conclude(GroupPhase $phase): bool
    {
        if ($this->phase !== GroupPhase::Running) {
            return false;
        }
        $this->phase = $phase;

        return true;
    }

    public function isSettled(): bool
    {
        return $this->remaining === 0;
    }

    /**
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

    public function clearSettledListeners(): void
    {
        $this->onSettled = [];
    }

    public function failure(): \Throwable
    {
        return $this->failure ?? throw IllegalStateTransition::of($this, $this->phase, 'read a failure');
    }

    /**
     * @return array<array-key, mixed> results keyed in insertion order; for a race, only the winner's entry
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
