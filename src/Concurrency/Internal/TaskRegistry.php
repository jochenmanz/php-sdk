<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Fiber;

/**
 * @internal
 */
final class TaskRegistry
{
    /** @var array<int, Task> by object id */
    private array $live = [];
    /** @var \WeakMap<Fiber, Task> */
    private \WeakMap $byFiber;

    public function __construct()
    {
        $this->byFiber = new \WeakMap();
    }

    public function add(Task $task): void
    {
        $this->byFiber[$task->fiber] = $task;
        $this->live[spl_object_id($task)] = $task;
    }

    public function remove(Task $task): void
    {
        unset($this->live[spl_object_id($task)]);
    }

    public function count(): int
    {
        return count($this->live);
    }

    /**
     * @return list<Task>
     */
    public function ready(): array
    {
        return array_values(array_filter($this->live, static fn(Task $task): bool => $task->isReady()));
    }

    public function current(): ?Task
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? null : $this->byFiber[$fiber] ?? null;
    }
}
