<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

use Dapr\Exceptions\TaskCancelled;

/**
 * Cancels tasks: aborts what a task waits on and its nested groups, then throws {@see TaskCancelled} into it so its
 * `finally` blocks run. A task that catches it and makes further calls stays alive until it ends.
 *
 * @internal
 */
final readonly class Cancellations
{
    /**
     * @param \Closure(Task, \Throwable): void $throwInto resumes a suspended task with the exception
     * @param \Closure(Task, \Throwable): void $end records that a task that never started has ended
     */
    public function __construct(
        private \Closure $throwInto,
        private \Closure $end,
    ) {}

    public function cancelGroup(Group $group): void
    {
        foreach ($group->tasks() as $task) {
            $this->cancel($task);
        }
    }

    private function cancel(Task $task): void
    {
        if ($task->isFinished() || !$task->requestCancellation()) {
            return;
        }
        match ($task->phase()) {
            TaskPhase::NotStarted => ($this->end)($task, new TaskCancelled()),
            TaskPhase::Suspended => $this->cancelSuspended($task),
            // A running task gets the exception at its next wait, see Task::suspendOn().
            TaskPhase::Running, TaskPhase::Finished => null,
        };
    }

    private function cancelSuspended(Task $task): void
    {
        $nested = $task->joinedGroup();
        if ($nested !== null) {
            $this->cancelGroup($nested);
        }
        $task->awaitedPromise()?->cancel();
        $task->deliverCancellation();
        ($this->throwInto)($task, new TaskCancelled());
    }
}
