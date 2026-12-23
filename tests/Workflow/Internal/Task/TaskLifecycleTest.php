<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow\Internal\Task;

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\Internal\Task\EventWaitTask;
use Dapr\Workflow\Internal\Task\RetryingTask;
use Dapr\Workflow\Internal\Task\TaskResolution;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\Internal\Task\ResolvableTask;
use Dapr\Workflow\TaskKind;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tasks resolve once; the handle retains the first outcome permanently.
 */
class TaskLifecycleTest extends TestCase
{
    public function testPendingTaskHasNoResultYet(): void
    {
        $task = new ResolvableTask(1, TaskKind::Activity, 'Echo');

        self::assertFalse($task->isCompleted());
        self::assertFalse($task->isFailed());
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no result yet');
        $task->getResult();
    }

    public function testCompletedTaskKeepsItsValueAndResolution(): void
    {
        $at = new TaskResolution(time: null, replay: false, order: 4);
        $task = new ResolvableTask(1, TaskKind::Activity, 'Echo');

        $task->complete(['answer' => 42], $at);

        self::assertTrue($task->isCompleted());
        self::assertFalse($task->isFailed());
        self::assertSame(['answer' => 42], $task->getResult());
        self::assertSame($at, $task->getResolution());
        self::assertNull($task->getException());
    }

    public function testFailedTaskRethrowsItsExceptionAndDescribesTheFailure(): void
    {
        $task = new ResolvableTask(1, TaskKind::Activity, 'Echo');

        $task->fail('Boom', 'it broke');

        self::assertTrue($task->isCompleted());
        self::assertTrue($task->isFailed());
        self::assertSame('Boom', $task->getFailureType());
        self::assertSame('it broke', $task->getFailureMessage());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Boom: it broke');
        $task->getResult();
    }

    public function testResolvedTaskRejectsASecondResolutionAndKeepsTheFirstOutcome(): void
    {
        $original = new LogicException('first failure');
        $task = new ResolvableTask(1, TaskKind::Activity, 'Echo');
        $task->fail('Boom', 'first failure', $original);

        try {
            $task->complete('late value');
            self::fail('A failed task must not complete');
        } catch (IllegalStateTransition) {
        }

        self::assertTrue($task->isFailed());
        self::assertSame($original, $task->getException());
        try {
            $task->getResult();
            self::fail('The original failure must still be thrown');
        } catch (LogicException $thrown) {
            self::assertSame($original, $thrown);
        }
    }

    public function testCompletedTaskRejectsAFailureAndAnotherCompletion(): void
    {
        $task = new ResolvableTask(1, TaskKind::Activity, 'Echo');
        $task->complete('first');

        foreach ([static fn() => $task->fail('Boom', 'late'), static fn() => $task->complete('second')] as $attempt) {
            try {
                $attempt();
                self::fail('A completed task must reject further transitions');
            } catch (IllegalStateTransition) {
            }
        }

        self::assertFalse($task->isFailed());
        self::assertSame('first', $task->getResult());
    }

    public function testRetryChainRejectsFurtherTransitionsOnceResolved(): void
    {
        $chain = $this->chain();
        $chain->complete('done');

        foreach ([static fn() => $chain->waitForTimer(99), static fn() => $chain->startNextAttempt(100)] as $move) {
            try {
                $move();
                self::fail('A resolved retry chain must reject further transitions');
            } catch (IllegalStateTransition) {
            }
        }

        self::assertSame(1, $chain->attempt());
        self::assertNull($chain->timerTaskId());
    }

    public function testRetryChainRejectsResolutionWhileItsTimerRuns(): void
    {
        $chain = $this->chain();
        $chain->waitForTimer(2);

        $this->expectException(IllegalStateTransition::class);
        $chain->complete('too early');
    }

    public function testStartNextAttemptRequiresARunningRetryTimer(): void
    {
        $this->expectException(IllegalStateTransition::class);
        $this->chain()->startNextAttempt(2);
    }

    public function testWaitForTimerRequiresAnAttemptInFlight(): void
    {
        $chain = $this->chain();
        $chain->waitForTimer(2);

        $this->expectException(IllegalStateTransition::class);
        $chain->waitForTimer(3);
    }

    public function testRetryChainAdvancesThroughAttemptsAndTimers(): void
    {
        $chain = $this->chain();

        $chain->waitForTimer(2);
        self::assertSame(2, $chain->timerTaskId());
        self::assertSame(1, $chain->attempt());
        self::assertSame(1, $chain->attemptTaskId());

        $chain->startNextAttempt(3);
        self::assertNull($chain->timerTaskId());
        self::assertSame(2, $chain->attempt());
        self::assertSame(3, $chain->attemptTaskId());
        self::assertSame(1, $chain->taskId, 'Retry chain keeps the sequence ID of its first attempt');
    }

    public function testOrchestratorCodeCanReadTheKindAsAString(): void
    {
        self::assertSame('childWorkflow', new ResolvableTask(1, TaskKind::ChildWorkflow, 'Child')->type);
    }

    public function testEventWaitWithoutTimeoutHasNoTimeoutTaskId(): void
    {
        $wait = new EventWaitTask('approved', timeoutTaskId: null);

        self::assertNull($wait->timeoutTaskId);
        self::assertSame(-1, $wait->taskId, 'Untimed event wait must not consume a sequence ID');
        self::assertSame(TaskKind::Event, $wait->kind);
        self::assertSame('approved', $wait->name);
    }

    public function testEventWaitWithTimeoutKeepsTheTimersSequenceId(): void
    {
        $wait = new EventWaitTask('approved', timeoutTaskId: 7);

        self::assertSame(7, $wait->timeoutTaskId);
        self::assertSame(7, $wait->taskId);
    }

    public function testOnlyActivitiesAndChildWorkflowsRetry(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RetryingTask(
            1,
            TaskKind::Timer,
            'timer',
            null,
            new RetryPolicy(maxAttempts: 2, firstRetryInterval: 1),
            new DateTimeImmutable(),
        );
    }

    private function chain(): RetryingTask
    {
        return new RetryingTask(
            1,
            TaskKind::Activity,
            'Flaky',
            null,
            new RetryPolicy(maxAttempts: 3, firstRetryInterval: 1),
            new DateTimeImmutable(),
        );
    }
}
