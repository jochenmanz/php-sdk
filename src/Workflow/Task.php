<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/**
 * Handle for a pending task in the workflow: an activity, child workflow, timer, event wait or
 * a whenAll/whenAny composite. The methods of the {@see WorkflowContext} return it.
 *
 * Once a task is resolved, the outcome stays on the handle. Yielding the same task
 * again returns the same value or throws the same exception instance, and schedules or consumes
 * nothing.
 *
 * @template-covariant T = mixed the type of the result
 */
interface Task
{
    /** Sequence ID in the workflow's history, or -1 for a task that has none. */
    public int $taskId { get; }

    public TaskKind $kind { get; }

    public string $name { get; }

    /** The kind as the string orchestrator code reads, always `$kind->value`. */
    public string $type { get; }

    /**
     * Whether the task has a result or a failure.
     */
    public function isCompleted(): bool;

    public function isFailed(): bool;

    /**
     * Waits for the task and returns its result, in a workflow without `yield`:
     *
     *     $receipt = $context->callActivity('Charge', $order, as: Receipt::class)->await();
     *
     * @return T
     *
     * @throws \LogicException outside the workflow function, also in another fiber
     * @throws \Throwable The failure of a failed task, usually TaskFailedException
     */
    public function await(): mixed;

    /**
     * EXPERIMENT: the old `await()` for workflows that use `yield`:
     *
     *     $receipt = yield from $context->callActivity('Charge', $order, as: Receipt::class)->yielded();
     *
     * @return \Generator<int, Task<T>, mixed, T>
     *
     * @throws \Throwable The failure of a failed task, usually TaskFailedException
     */
    public function yielded(): \Generator;

    /**
     * The task's value, or the task's exception when it failed.
     *
     * @return T
     *
     * @throws \LogicException When the task is not resolved yet
     * @throws \Throwable The failure of a failed task, usually TaskFailedException
     */
    public function getResult(): mixed;

    /**
     * The exception of a failed task, or null.
     */
    public function getException(): ?\Throwable;

    public function getFailureType(): ?string;

    public function getFailureMessage(): ?string;
}
