<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TaskResultTest extends TestCase
{
    public function testFailedActivityThrowsTaskFailedExceptionWithTheProtocolDetails(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            try {
                yield $ctx->callActivity('Charge');
            } catch (TaskFailedException $e) {
                $seen[] = [
                    $e->taskName,
                    $e->taskKind,
                    $e->errorType,
                    $e->errorMessage,
                    $e->stackTrace,
                    $e->isNonRetriable,
                    $e->innerFailure?->errorType,
                    $e->innerFailure?->errorMessage,
                    $e->innerFailure?->stackTrace,
                    $e->innerFailure?->isNonRetriable,
                    $e->innerFailure?->innerFailure?->errorType,
                    $e->getMessage(),
                    $e instanceof RuntimeException,
                ];
            }
        });

        $harness->turn();
        $harness->turn([
            ReplayHarness::failed(1, 'App\\Declined', 'card declined', [
                'stackTrace' => '#0 Charge.php',
                'isNonRetriable' => true,
                'innerFailure' => [
                    'errorType' => 'Gateway',
                    'errorMessage' => 'refused',
                    'stackTrace' => null,
                    'isNonRetriable' => false,
                    'innerFailure' => ['errorType' => 'Socket', 'errorMessage' => 'reset'],
                ],
            ]),
        ]);

        $this->assertSame(
            [
                [
                    'Charge',
                    'activity',
                    'App\\Declined',
                    'card declined',
                    '#0 Charge.php',
                    true,
                    'Gateway',
                    'refused',
                    null,
                    false,
                    'Socket',
                    'App\\Declined: card declined',
                    true,
                ],
            ],
            $harness->observed(),
        );
        $harness->assertReplayStable();
    }

    public function testFailedChildWorkflowThrowsTaskFailedExceptionOfKindChildWorkflow(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            try {
                yield $ctx->callChildWorkflow('Fulfil');
            } catch (TaskFailedException $e) {
                $seen[] = [$e->taskName, $e->taskKind, $e->errorType, $e->errorMessage, $e->isNonRetriable];
            }
        });

        $harness->turn();
        $harness->turn([ReplayHarness::childFailed(1, 'Fulfilment', 'out of stock')]);

        $this->assertSame([['Fulfil', 'childWorkflow', 'Fulfilment', 'out of stock', false]], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testFailureWithoutDetailsKeepsTheLegacyDefaults(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            try {
                yield $ctx->callActivity('Charge');
            } catch (RuntimeException $e) {
                $seen[] = [$e::class, $e->getMessage()];
            }
        });

        $harness->turn();
        $harness->turn([['type' => 'taskFailed', 'taskId' => 1]]);

        $this->assertSame([[TaskFailedException::class, 'ActivityFailed: Activity failed']], $harness->observed());
    }

    public function testResultOfAnUnresolvedTaskThrowsLogicException(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $task = $ctx->callActivity('Work');
            $seen[] = [$task->isCompleted(), $task->isFailed()];
            try {
                $task->getResult();
            } catch (LogicException) {
                $seen[] = 'logic';
            }
            $seen[] = yield $task;
            $seen[] = [$task->isCompleted(), $task->isFailed(), $task->getResult()];
        });

        $harness->turn();
        $this->assertSame([[false, false], 'logic'], $harness->observed());

        $harness->turn([ReplayHarness::completed(1, 'done')]);
        $this->assertSame([[false, false], 'logic', 'done', [true, false, 'done']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testFailedTaskExposesItsFailureAndRethrowsItFromGetResult(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $task = $ctx->callActivity('Work');
            try {
                yield $task;
            } catch (TaskFailedException $e) {
                $seen[] = [
                    $task->isCompleted(),
                    $task->isFailed(),
                    $task->getFailureType(),
                    $task->getFailureMessage(),
                ];
                try {
                    $task->getResult();
                } catch (TaskFailedException $again) {
                    $seen[] = $again === $e;
                }
            }
        });

        $harness->turn();
        $harness->turn([ReplayHarness::failed(1, 'Boom', 'bad')]);

        $this->assertSame([[true, true, 'Boom', 'bad'], true], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testReYieldingATaskReturnsItsMemoisedResultAndSchedulesNothing(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $work = $ctx->callActivity('Work');
            $first = yield $work;
            $second = yield $work;
            $seen[] = [$first, $second];
            $seen[] = yield $ctx->callActivity('Next');
        });

        $harness->turn();
        $resumed = $harness->turn([ReplayHarness::completed(1, 'r')]);

        $this->assertSame([ScheduleTask::class], ReplayHarness::actionClasses($resumed->actions));
        $this->assertSame([2], array_keys($resumed->actions));
        $this->assertSame('Next', $resumed->actions[2]->name);
        $this->assertSame([['r', 'r']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testReYieldingAFailedTaskThrowsTheSameExceptionInstance(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $work = $ctx->callActivity('Work');
            $caught = [];
            foreach ([1, 2] as $attempt) {
                try {
                    yield $work;
                } catch (TaskFailedException $e) {
                    $caught[] = $e;
                }
            }
            $seen[] = [count($caught), $caught[0] === $caught[1]];
        });

        $harness->turn();
        $harness->turn([ReplayHarness::failed(1)]);

        $this->assertSame([[2, true]], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testReYieldingAnEventWaitDoesNotConsumeASecondEvent(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $wait = $ctx->waitForExternalEvent('go');
            $first = yield $wait;
            $again = yield $wait;
            $next = yield $ctx->waitForExternalEvent('go');
            $seen[] = [$first, $again, $next];
        });

        $harness->turn();
        $harness->turn([ReplayHarness::eventRaised('go', 'one')]);
        $harness->turn([ReplayHarness::eventRaised('go', 'two')]);

        $this->assertSame([['one', 'one', 'two']], $harness->observed());
        $harness->assertReplayStable();
    }
}
