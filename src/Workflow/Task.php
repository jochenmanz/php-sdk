<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/**
 * Handle for a pending task in the workflow: an activity, child workflow, timer, event wait or
 * a whenAll/whenAny composite. The methods of the {@see WorkflowContext} return it.
 *
 * Once a task is resolved, the outcome stays on the handle. Waiting for the same task
 * again returns the same value or throws the same exception instance, and schedules or consumes
 * nothing.
 *
 * @template-covariant T = mixed the type of the result
 */
interface Task
{
    public TaskKind $kind { get; }

    public string $name { get; }

    /**
     * Whether the task has a result or a failure.
     */
    public function isCompleted(): bool;

    public function isFailed(): bool;

    /**
     * Waits for the task and returns its result:
     *
     *     $receipt = $context->callActivity('Charge', $order, as: Receipt::class)->await();
     *
     * It works in the workflow function and in the functions that this calls. In a `finally` block it returns null
     * while the block runs only because the turn is over; Dapr then records nothing of what the block does.
     *
     * @return T
     *
     * @throws \LogicException In another fiber or outside the workflow; the workflow then fails, even if it catches this
     * @throws \Throwable The failure of a failed task, usually TaskFailedException
     */
    public function await(): mixed;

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
}
