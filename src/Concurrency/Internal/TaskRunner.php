<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Concurrency\Context;
use Dapr\Exceptions\TaskCancelled;
use Fiber;

/**
 * Owns the fibers of all tasks: starts them, resumes them, and cancels them. It never polls or waits; the
 * {@see \Dapr\Concurrency\Scheduler} decides when a task may advance.
 *
 * @internal
 */
final class TaskRunner
{
    /** @var array<int, Task> tasks that have not finished, by object id */
    private array $live = [];
    /** @var \WeakMap<Fiber, Task> */
    private \WeakMap $byFiber;

    private Cancellations $cancellations;

    public function __construct()
    {
        $this->byFiber = new \WeakMap();
        $this->cancellations = new Cancellations($this->advance(...), $this->end(...));
    }

    public function liveCount(): int
    {
        return count($this->live);
    }

    /** The task whose fiber is executing, or null outside any task (and inside a foreign fiber). */
    public function current(): ?Task
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? null : $this->byFiber[$fiber] ?? null;
    }

    /**
     * Creates the tasks of a group, each with the context of the fiber that calls this, then starts them in order.
     *
     * @param array<array-key, \Closure> $closures
     */
    public function launch(Group $group, array $closures): void
    {
        $context = Context::current();
        foreach ($closures as $key => $closure) {
            $fiber = new Fiber(static function () use ($context, $closure): mixed {
                $context->apply();

                return $closure();
            });
            $task = new Task($fiber, $group, $key);
            $this->byFiber[$fiber] = $task;
            $this->live[spl_object_id($task)] = $task;
            $group->add($task);
        }
        foreach ($group->tasks() as $task) {
            if ($task->phase() !== TaskPhase::NotStarted) {
                continue; // a failing sibling already cancelled it
            }
            $this->advance($task);
        }
    }

    /**
     * Advances every task that can go on: not started, or whose promise or nested group has settled. A task that an
     * earlier advance cancelled is skipped.
     *
     * @return int how many tasks it advanced
     */
    public function advanceReady(): int
    {
        $advanced = 0;
        foreach ($this->live as $task) {
            if (!$task->isReady()) {
                continue;
            }
            $this->advance($task);
            ++$advanced;
        }

        return $advanced;
    }

    /** A live task that waits on a promise, or null when none does. */
    public function waitingOnPromise(): ?Task
    {
        return array_find($this->live, static fn(Task $task): bool => $task->awaitedPromise() !== null);
    }

    public function cancelGroup(Group $group): void
    {
        $this->cancellations->cancelGroup($group);
    }

    /** Starts or resumes the task, or throws into it, and records how it ended or that it waits again. */
    public function advance(Task $task, ?\Throwable $throwInto = null): void
    {
        $started = $task->phase() !== TaskPhase::NotStarted;
        $task->wake();
        try {
            match (true) {
                $throwInto !== null => $task->fiber->throw($throwInto),
                $started => $task->fiber->resume(),
                default => $task->fiber->start(),
            };
        } catch (\Throwable $failure) {
            $this->end($task, $failure);

            return;
        }
        if ($task->fiber->isTerminated()) {
            $this->end($task, null);
        }
    }

    private function end(Task $task, ?\Throwable $failure): void
    {
        $task->finish();
        unset($this->live[spl_object_id($task)]);
        $group = $task->group;
        if ($failure === null) {
            $group->returned($task->key, $task->fiber->getReturn());

            return;
        }
        $causedByCancellation = $failure instanceof TaskCancelled && $task->cancellation() !== Cancellation::None;
        if (!$causedByCancellation && $group->fail($failure)) {
            $this->cancelGroup($group);
        }
    }
}
