<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Concurrency\Context;
use Dapr\Exceptions\TaskCancelled;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * @internal
 */
// @mago-expect lint:kan-defect — launching, resuming, ending, and cancelling tasks are mutually recursive (failures cancel groups, cancellations resume tasks)
final class TaskRunner
{
    public function __construct(
        private readonly TaskRegistry $tasks,
        private readonly HostWaiter $waiter,
    ) {}

    /**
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
                continue;
            }
            $this->advance($task);
        }
    }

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
     * Cancels every task in the group. Tasks suspended on a nested group wait until that group settles (including
     * cleanup) before receiving {@see TaskCancelled}, so descendants unwind first.
     */
    public function cancelGroup(Group $group): void
    {
        foreach ($group->tasks() as $task) {
            $this->cancel($task);
        }
    }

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
        } // Otherwise a descendant is still cleaning up; pump() will deliver once it settles.
    }
}
