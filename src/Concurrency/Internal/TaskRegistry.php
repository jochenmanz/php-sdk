<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Fiber;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * The tasks that have not finished, and which fiber belongs to which task.
 *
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
     * The tasks that can go on: not started, or whose promise or nested group has settled.
     *
     * @return list<Task>
     */
    public function ready(): array
    {
        return array_values(array_filter($this->live, static fn(Task $task): bool => $task->isReady()));
    }

    /** The task whose fiber is executing, or null outside any task (and inside a foreign fiber). */
    public function current(): ?Task
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? null : $this->byFiber[$fiber] ?? null;
    }

    /** A live task that waits on a promise, or null when none does. */
    public function waitingOnPromise(): ?Task
    {
        return array_find($this->live, static fn(Task $task): bool => $task->suspendedOn() instanceof PromiseInterface);
    }
}
