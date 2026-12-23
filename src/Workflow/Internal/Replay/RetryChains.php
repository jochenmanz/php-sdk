<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Task\RetryingTask;
use Dapr\Workflow\Internal\Task\TaskResolution;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\TaskKind;
use DateTimeImmutable;

/**
 * Advances tasks with a retry policy: attempt, timer, next attempt.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one step per state of a chain
final readonly class RetryChains
{
    public function __construct(
        private RecordedHistory $history,
        private ReplayClock $clock,
        private TaskSchedule $schedule,
        private TaskIds $ids,
    ) {}

    /**
     * Return the next step of a retry chain from the in-flight attempt or timer history.
     * Applying a step may allocate sequence IDs (the timer or next attempt), so the chain advances
     * only when the executor reaches it in ascending history order.
     */
    public function transition(RetryingTask $chain): ?Transition
    {
        $timerTaskId = $chain->timerTaskId();
        if ($timerTaskId !== null) {
            $fired = $this->history->results[$timerTaskId] ?? null;

            return $fired === null ? null : new Transition($fired['at']->order, fn() => $this->scheduleRetryAttempt(
                    $chain,
                ));
        }

        $failure = $this->history->failures[$chain->attemptTaskId()] ?? null;
        if ($failure !== null) {
            return new Transition($failure['at']->order, fn() => $this->onAttemptFailed(
                $chain,
                $failure['failure'],
                $failure['at'],
            ));
        }

        $completed = $this->history->results[$chain->attemptTaskId()] ?? null;
        if ($completed !== null) {
            return new Transition($completed['at']->order, static fn() => $chain->complete(
                $completed['value'],
                $completed['at'],
            ));
        }

        return null;
    }

    /**
     * Handle a failed attempt by either terminating the chain with its exception or arming the retry timer.
     *
     * The timer fires at the orchestration time of the failure delivery turn plus `delay(n)`; the wall
     * clock is never read. Deadlines past the maximum protobuf Timestamp (9999-12-31T23:59:59.999999999Z)
     * cannot be encoded, and represent a retry that would never fire, so the chain fails immediately
     * instead of clamping.
     *
     * @throws NonDeterministicWorkflowException When history holds another kind of task at the timer's ID
     */
    private function onAttemptFailed(RetryingTask $chain, FailureDetails $failure, TaskResolution $at): void
    {
        $exception = new TaskFailedException($chain->name, $chain->type, $failure);
        $decidedAt = $at->time ?? $this->clock->now();

        $fireAt = $this->shouldRetry($chain, $exception, $decidedAt)
            ? TimerRange::afterMilliseconds($decidedAt, $chain->policy->delay($chain->attempt()))
            : null;
        if ($fireAt === null) {
            $chain->fail($failure->errorType, $failure->errorMessage, $exception, $at);
            return;
        }

        $timerTaskId = $this->schedule->allocate(
            TaskKind::Timer,
            $chain->kind === TaskKind::Activity ? 'activityRetry' : 'childWorkflowRetry',
            fn(): OrchestrationAction => $this->retryTimer($chain, $fireAt),
        );
        $chain->waitForTimer($timerTaskId);
    }

    /**
     * The timer between two attempts, with the origin the sidecar records for it: the activity's task
     * execution ID, or the first attempt's instance ID for a child workflow.
     */
    private function retryTimer(RetryingTask $chain, DateTimeImmutable $fireAt): OrchestrationAction
    {
        $name = $chain->name . '-retry';

        return $chain->kind === TaskKind::ChildWorkflow
            ? new CreateChildWorkflowRetryTimer(
                $name,
                $fireAt,
                $this->ids->childWorkflow($chain->taskId, $chain->instanceId),
            )
            : new CreateActivityRetryTimer($name, $fireAt, $this->ids->taskExecutionId($chain->taskId));
    }

    /**
     * Whether a failed attempt is retried. A policy's `handle` comes after the fixed limits, so it
     * only sees failures that could still be retried.
     */
    private function shouldRetry(RetryingTask $chain, TaskFailedException $failure, DateTimeImmutable $decidedAt): bool
    {
        $policy = $chain->policy;

        if ($chain->attempt() >= $policy->maxAttempts) {
            return false;
        }
        // A failed replay check is not a transient fault: another attempt would fail the same way.
        if ($failure->isNonRetriable || $failure->errorType === NonDeterministicWorkflowException::class) {
            return false;
        }
        if ($policy->handle !== null && !($policy->handle)($failure)) {
            return false;
        }

        // Orchestration times only: the window is measured between two history timestamps.
        return (
            $policy->retryTimeout === null
            || (self::microseconds($decidedAt) - self::microseconds($chain->startedAt))
            <= ($policy->retryTimeout * 1000)
        );
    }

    /**
     * The retry timer fired: schedule the next attempt. An activity attempt carries the chain's task
     * execution ID. A child-workflow attempt gets its own instance ID (the explicit one, reused, when
     * given) and points back at the first attempt's instance ID.
     *
     * @throws NonDeterministicWorkflowException When history holds another task at the attempt's ID
     */
    private function scheduleRetryAttempt(RetryingTask $chain): void
    {
        $chain->startNextAttempt($this->schedule->allocate(
            $chain->kind,
            $chain->name,
            fn(int $attemptTaskId): OrchestrationAction => $this->retryAttempt($chain, $attemptTaskId),
        ));
    }

    private function retryAttempt(RetryingTask $chain, int $taskId): OrchestrationAction
    {
        if ($chain->kind === TaskKind::Activity) {
            return new ScheduleTask(
                $chain->name,
                $chain->input,
                $this->ids->taskExecutionId($chain->taskId),
                $chain->appId,
                $chain->propagation,
            );
        }

        return new CreateChildWorkflow(
            $this->ids->childWorkflow($taskId, $chain->instanceId),
            $chain->name,
            $chain->input,
            retryParentInstanceId: $this->ids->childWorkflow($chain->taskId, $chain->instanceId),
            appId: $chain->appId,
            propagation: $chain->propagation,
        );
    }

    private static function microseconds(DateTimeImmutable $time): int
    {
        return ((int) $time->format('U') * 1_000_000) + (int) $time->format('u');
    }
}
