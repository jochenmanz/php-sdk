<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Concurrency\Context;
use Dapr\Exceptions\TaskCancelled;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * Owns the fibers of all tasks: starts them, resumes them, and cancels them. It never polls or waits; the
 * {@see \Dapr\Concurrency\Scheduler} decides when a task may advance.
 *
 * @internal
 */
// @mago-expect lint:kan-defect — starting, resuming, ending and cancelling a task recurse into each other (a failure cancels
// the group, a cancellation resumes tasks), so they stay in one class instead of calling back across a split
final class TaskRunner
{
    public function __construct(
        private readonly TaskRegistry $tasks,
        private readonly HostWaiter $waiter,
    ) {}

    /**
     * Creates the tasks of a group, each with the context of the fiber that calls this, then starts them in order.
     *
     * @param array<array-key, \Closure> $closures
     */
    public function launch(Group $group, array $closures): void
    {
        $context = Context::current();
        foreach ($closures as $key => $closure) {
            $task = Task::spawn($closure, $context, $group, $key);
            $this->tasks->add($task);
            $group->add($task);
        }
        foreach ($group->tasks() as $task) {
            if (!$task->isReady()) {
                continue; // a failing sibling already cancelled it
            }
            $this->advance($task);
        }
    }

    /**
     * Advances the tasks that can go on, skipping one that an earlier advance cancelled.
     *
     * @return int how many tasks it advanced
     */
    public function advanceReady(): int
    {
        $advanced = 0;
        foreach ($this->tasks->ready() as $task) {
            if (!$task->isReady()) {
                continue;
            }
            $this->advance($task);
            ++$advanced;
        }

        return $advanced;
    }

    /**
     * Cancels every task of the group. A task that waits on a nested group stays suspended until that group has
     * ended, cleanup included, and only then gets {@see TaskCancelled}: its descendants unwind first.
     */
    public function cancelGroup(Group $group): void
    {
        foreach ($group->tasks() as $task) {
            $this->cancel($task);
        }
    }

    /** Advances the task and records how it ended, or that it waits again. */
    public function advance(Task $task): void
    {
        $failure = $task->drive();
        if ($failure !== null || $task->fiber->isTerminated()) {
            $this->end($task, $failure);
        }
    }

    private function end(Task $task, ?\Throwable $failure): void
    {
        $task->finish();
        $this->tasks->remove($task);
        if ($task->group->taskEnded($task, $failure)) {
            $this->cancelGroup($task->group);
        }
        if ($task->group->isSettled()) {
            $this->waiter->enqueueFrom($task->group);
        }
    }

    private function cancel(Task $task): void
    {
        match ($task->requestCancellation()) {
            CancelStep::Nothing => null,
            CancelStep::DropUnstarted => $this->end($task, new TaskCancelled()),
            CancelStep::AbortCall => $this->abortCall($task),
            CancelStep::UnwindDescendants => $this->unwindDescendants($task),
        };
    }

    private function abortCall(Task $task): void
    {
        $awaited = $task->suspendedOn();
        if ($awaited instanceof PromiseInterface) {
            $awaited->cancel();
        }
        $this->advance($task);
    }

    private function unwindDescendants(Task $task): void
    {
        $nested = $task->suspendedOn();
        if (!$nested instanceof Group) {
            return;
        }
        $this->cancelGroup($nested);
        if ($nested->isSettled()) {
            $this->advance($task);
        } // else some descendant still cleans up: the pump delivers once the group has ended
    }
}
