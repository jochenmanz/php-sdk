<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Internal;

use Dapr\Workflow\Runtime\CompositeTask;
use Dapr\Workflow\Runtime\EventWaitTask;
use Dapr\Workflow\Runtime\ReplayState;
use Dapr\Workflow\Runtime\RetryingTask;
use Dapr\Workflow\Runtime\Task;
use Dapr\Workflow\Runtime\TaskFailedException;
use Dapr\Workflow\Runtime\TaskResolution;
use Dapr\Workflow\Runtime\WhenAnyTask;

/**
 * Finds the outcome of a yielded task in the history.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect — one small branch per kind of task and outcome
final readonly class TaskResolver
{
    public function __construct(
        private ReplayState $state,
        private RetryChains $retries,
        private EventWaits $events,
    ) {}

    /**
     * Resolve the yielded task from history. Returns false if it remains pending.
     *
     * Transitions within the yielded tree are applied in ascending history order across all leaves,
     * stopping as soon as the root settles. Tasks outside the tree are not advanced. Following history
     * order rather than array order guarantees identical sequence IDs (such as retry timers and next
     * attempts) on every replay.
     */
    public function resolve(Task $root): bool
    {
        if (
            $root instanceof CompositeTask
            && array_all(
                $root->getChildren(),
                static fn(Task $task): bool => (
                    !$task instanceof CompositeTask
                    && !$task instanceof RetryingTask
                    && !$task instanceof EventWaitTask
                ),
            )
        ) {
            return $this->resolveBatch($root);
        }

        $cursor = -1;

        while (true) {
            if ($root instanceof CompositeTask) {
                $root->evaluate($cursor);
            }
            if ($root->isCompleted()) {
                $this->resumeAt($root->getResolution());
                return true;
            }

            $next = $this->nextTransition($root, $cursor);
            if ($next === null) {
                return false;
            }

            ($next->apply)();
            $cursor = max($cursor, $next->order);
        }
    }

    /**
     * Return the earliest transition across all leaves under `$root`.
     *
     * A settled leaf positioned past `$cursor` emits a no-op transition that advances the cursor
     * so composites observe it at its actual position in history.
     */
    private function nextTransition(Task $root, int $cursor): ?Transition
    {
        $next = null;
        $waitingForEvent = [];

        foreach ($this->leavesOf($root) as $leaf) {
            $candidate = $this->transitionOf($leaf, $cursor, $waitingForEvent);
            if ($candidate !== null && ($next === null || $candidate->order < $next->order)) {
                $next = $candidate;
            }
        }

        return $next;
    }

    /**
     * The tasks under $root that resolve on their own, in depth-first child order. Resolved
     * composites count as leaves, and a task reachable twice appears once.
     *
     * @return list<Task>
     */
    private function leavesOf(Task $root): array
    {
        /** @var \SplObjectStorage<Task, null> $leaves */
        $leaves = new \SplObjectStorage();
        self::collectLeaves($root, $leaves);

        return iterator_to_array($leaves, preserve_keys: false);
    }

    /**
     * @param \SplObjectStorage<Task, null> $leaves
     */
    private static function collectLeaves(Task $task, \SplObjectStorage $leaves): void
    {
        if (!$task instanceof CompositeTask || $task->isCompleted()) {
            $leaves->offsetSet($task);

            return;
        }
        foreach ($task->getChildren() as $child) {
            self::collectLeaves($child, $leaves);
        }
    }

    /**
     * @param array<string, true> $waitingForEvent Event names whose first pending wait was already visited
     */
    private function transitionOf(Task $leaf, int $cursor, array &$waitingForEvent): ?Transition
    {
        if ($leaf->isCompleted()) {
            $order = $leaf->getResolution()->order ?? -1;

            return $order > $cursor ? new Transition($order, static function (): void {}) : null;
        }

        if ($leaf instanceof EventWaitTask) {
            return $this->events->transition($leaf, $waitingForEvent);
        }

        if ($leaf instanceof RetryingTask) {
            return $this->retries->transition($leaf);
        }

        $failure = $this->state->completedTaskFailures[$leaf->taskId] ?? null;
        if ($failure !== null) {
            $exception = new TaskFailedException($leaf->name, $leaf->type, $failure['failure']);

            return new Transition($failure['at']->order, static fn() => $leaf->fail(
                $failure['failure']->errorType,
                $failure['failure']->errorMessage,
                $exception,
                $failure['at'],
            ));
        }

        $completed = $this->state->completedTaskResults[$leaf->taskId] ?? null;
        if ($completed !== null) {
            return new Transition($completed['at']->order, static fn() => $leaf->complete(
                $completed['value'],
                $completed['at'],
            ));
        }

        return null;
    }

    /** Awaiting an older result cannot rewind the workflow clock or its replay flag. */
    private function resumeAt(?TaskResolution $at): void
    {
        if ($at === null || $at->order <= $this->state->resumedThrough) {
            return;
        }
        $this->state->resumedThrough = $at->order;
        $current = $this->state->currentDateTime;
        if ($at->time !== null && ($current === null || $at->time > $current)) {
            $this->state->currentDateTime = $at->time;
        }
        $this->state->isReplaying = $at->replay;
    }

    /**
     * Independent leaves have one immutable history position. Visit them once in
     * that order, stopping at the first winner or failure without advancing losers.
     */
    private function resolveBatch(CompositeTask $root): bool
    {
        $ready = [];
        $waiting = [];
        foreach ($root->getChildren() as $child) {
            $transition = $this->transitionOf($child, -1, $waiting);
            if ($transition !== null) {
                $ready[$transition->order] = [$child, $transition->apply];
            }
        }
        ksort($ready);
        $cursor = -1;
        foreach ($ready as $cursor => [$child, $apply]) {
            $apply();
            if ($root instanceof WhenAnyTask || $child->isFailed()) {
                break;
            }
        }
        $root->evaluate($cursor);
        $this->resumeAt($root->getResolution());
        return $root->isCompleted();
    }
}
