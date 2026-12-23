<?php

declare(strict_types=1);

use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\Runtime\CompositeTask;
use Dapr\Workflow\Runtime\EventWaitTask;
use Dapr\Workflow\Runtime\RetryingTask;
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\Task;
use Dapr\Workflow\Runtime\TaskKind;
use Dapr\Workflow\Runtime\TaskResolution;
use PHPUnit\Framework\TestCase;

/**
 * Tasks resolve once; the handle retains the first outcome permanently.
 */
class TaskLifecycleTest extends TestCase
{
    public function testPendingTaskHasNoResultYet(): void
    {
        $task = new Task(1, 'activity', 'Echo');

        self::assertFalse($task->isCompleted());
        self::assertFalse($task->isFailed());
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no result yet');
        $task->getResult();
    }

    public function testCompletedTaskKeepsItsValueAndResolution(): void
    {
        $at = new TaskResolution(time: null, replay: false, order: 4);
        $task = new Task(1, 'activity', 'Echo');

        $task->complete(['answer' => 42], $at);

        self::assertTrue($task->isCompleted());
        self::assertFalse($task->isFailed());
        self::assertSame(['answer' => 42], $task->getResult());
        self::assertSame($at, $task->getResolution());
        self::assertNull($task->getException());
    }

    public function testFailedTaskRethrowsItsExceptionAndDescribesTheFailure(): void
    {
        $task = new Task(1, 'activity', 'Echo');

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
        $task = new Task(1, 'activity', 'Echo');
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
        $task = new Task(1, 'activity', 'Echo');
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

    public function testTaskKindAsEnumAndAsStringBuildTheSameTask(): void
    {
        $fromString = new Task(1, 'childWorkflow', 'Child');
        $fromEnum = new Task(1, TaskKind::ChildWorkflow, 'Child');

        self::assertSame(TaskKind::ChildWorkflow, $fromString->kind);
        self::assertSame($fromEnum->kind, $fromString->kind);
        self::assertSame('childWorkflow', $fromString->type, 'Orchestrator code reads the kind as this string');
    }

    public function testCompositeTaskStillAcceptsItsKindAsAString(): void
    {
        $composite = new class('whenAll', []) extends CompositeTask {
            #[\Override]
            public function evaluate(int $cursor): void {}
        };

        self::assertSame(TaskKind::WhenAll, $composite->kind);
        self::assertSame('whenAll', $composite->type);
    }

    public function testUnknownTaskKindIsRejected(): void
    {
        $this->expectException(ValueError::class);
        new Task(1, 'cronjob', 'Nightly');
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
            'timer',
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
            'activity',
            'Flaky',
            null,
            new RetryPolicy(maxAttempts: 3, firstRetryInterval: 1),
            new DateTimeImmutable(),
        );
    }
}
