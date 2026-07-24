<?php

use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\ContinueAsNewException;
use Dapr\Workflow\Runtime\OrchestrationExecutor;
use Dapr\Workflow\Runtime\OrchestrationResult;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\Task;
use Dapr\Workflow\Runtime\WorkflowContext;

require_once __DIR__ . '/DaprTests.php';

class OrchestrationExecutorTest extends DaprTests
{
    public function testSimpleWorkflowProducesActions()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                $result = yield $ctx->callActivity('ProcessOrder', ['orderId' => 1]);
                return $result;
            },
            ['orderId' => 1],
            [],
            [],
        );

        $this->assertInstanceOf(OrchestrationResult::class, $result);
        $this->assertCount(1, $result->actions);
        $this->assertArrayHasKey(1, $result->actions);
        $this->assertSame('scheduleTask', $result->actions[1]['type']);
        $this->assertSame('ProcessOrder', $result->actions[1]['name']);
        $this->assertSame(1, $result->actions[1]['taskId']);
    }

    public function testSequentialActivitiesProduceOnePendingAction()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                yield $ctx->callActivity('Step1');
                yield $ctx->callActivity('Step2');
                yield $ctx->callActivity('Step3');
            },
            null,
            [],
            [],
        );

        $this->assertCount(1, $result->actions);
        $this->assertArrayHasKey(1, $result->actions);
        $this->assertSame('Step1', $result->actions[1]['name']);
    }

    public function testTaskIdIncrementsSequentially()
    {
        $executor = new OrchestrationExecutor('test-1');

        // First run: yields task 1
        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                yield $ctx->callActivity('Step1');
                yield $ctx->callActivity('Step2');
            },
            null,
            [],
            [],
        );

        $this->assertCount(1, $result->actions);
        $this->assertSame(1, $result->actions[1]['taskId']);

        // Second run: task 1 completed, yields task 2
        $pastEvents = [
            ['type' => 'executionStarted'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Step1', 'input' => null],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'done'],
        ];

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                yield $ctx->callActivity('Step1');
                yield $ctx->callActivity('Step2');
            },
            null,
            $pastEvents,
            [],
        );

        $this->assertCount(1, $result->actions);
        $this->assertSame(2, $result->actions[2]['taskId']);
        $this->assertSame('Step2', $result->actions[2]['name']);
    }

    public function testCompletedTaskIsReplayedAndSkipped()
    {
        $executor = new OrchestrationExecutor('test-1');

        $pastEvents = [
            ['type' => 'executionStarted'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Step1', 'input' => null],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'done'],
        ];

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                $r1 = yield $ctx->callActivity('Step1');
                $r2 = yield $ctx->callActivity('Step2');
                return [$r1, $r2];
            },
            null,
            $pastEvents,
            [],
        );

        // Step1 is completed (replayed), so only Step2 should be in pending actions
        $this->assertCount(1, $result->actions);
        $this->assertArrayHasKey(2, $result->actions);
        $this->assertSame('Step2', $result->actions[2]['name']);
    }

    public function testNewEventCompletesTaskAndProducesSubsequentActions()
    {
        $executor = new OrchestrationExecutor('test-1');

        // Past: Step1 scheduled but not completed
        $pastEvents = [
            ['type' => 'executionStarted'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Step1', 'input' => null],
        ];

        // New: Step1 completed
        $newEvents = [
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'step1-result'],
        ];

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                $r1 = yield $ctx->callActivity('Step1');
                $r2 = yield $ctx->callActivity('Step2', ['prev' => $r1]);
                return [$r1, $r2];
            },
            null,
            $pastEvents,
            $newEvents,
        );

        // Step1 completed, so generator advances and schedules Step2
        $this->assertCount(1, $result->actions);
        $this->assertArrayHasKey(2, $result->actions);
        $this->assertSame('Step2', $result->actions[2]['name']);
    }

    public function testTaskIdPreservedInAction()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                yield $ctx->callActivity('First');
            },
            null,
            [],
            [],
        );

        // Task ID should be preserved in the action
        $this->assertArrayHasKey(1, $result->actions);
        $this->assertSame(1, $result->actions[1]['taskId']);
    }

    public function testContinueAsNewThrowsException()
    {
        $executor = new OrchestrationExecutor('test-1');

        $this->expectException(ContinueAsNewException::class);

        $executor->execute(
            function (WorkflowContext $ctx) {
                $ctx->continueAsNew(['restart' => true]);
            },
            null,
            [],
            [],
        );
    }

    public function testContinueAsNewExceptionHasNewInput()
    {
        $newInput = ['iteration' => 5];
        $exception = new ContinueAsNewException($newInput);

        $this->assertSame($newInput, $exception->newInput);
        $this->assertSame('Workflow continuing as new instance', $exception->getMessage());
    }

    public function testFailedTaskThrowsInGenerator()
    {
        $executor = new OrchestrationExecutor('test-1');

        $pastEvents = [
            ['type' => 'executionStarted'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'FailingActivity', 'input' => null],
            ['type' => 'taskFailed', 'taskId' => 1, 'failureDetails' => [
                'errorType' => 'CustomError',
                'errorMessage' => 'Activity exploded',
            ]],
        ];

        $caught = false;
        try {
            $executor->execute(
                function (WorkflowContext $ctx) {
                    $result = yield $ctx->callActivity('FailingActivity');
                    return $result;
                },
                null,
                $pastEvents,
                [],
            );
        } catch (\RuntimeException $e) {
            $caught = true;
            $this->assertStringContainsString('CustomError', $e->getMessage());
            $this->assertStringContainsString('Activity exploded', $e->getMessage());
        }

        $this->assertTrue($caught, 'Expected RuntimeException from failed task');
    }

    public function testTimerActionProducesPendingAction()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                yield $ctx->createTimer(5);
            },
            null,
            [],
            [],
        );

        $this->assertCount(1, $result->actions);
        $this->assertArrayHasKey(1, $result->actions);
        $this->assertSame('createTimer', $result->actions[1]['type']);
    }

    public function testCustomStatusSetBeforePendingTask()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                $ctx->setCustomStatus('processing');
                yield $ctx->callActivity('Step1');
            },
            null,
            [],
            [],
        );

        $this->assertSame('processing', $result->customStatus);
    }

    public function testMultipleReplayEventsBuildCorrectState()
    {
        $executor = new OrchestrationExecutor('test-1');

        $pastEvents = [
            ['type' => 'executionStarted'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Step1', 'input' => null],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'r1'],
            ['type' => 'taskScheduled', 'taskId' => 2, 'name' => 'Step2', 'input' => null],
            ['type' => 'taskCompleted', 'taskId' => 2, 'result' => 'r2'],
        ];

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                $r1 = yield $ctx->callActivity('Step1');
                $r2 = yield $ctx->callActivity('Step2');
                $r3 = yield $ctx->callActivity('Step3');
                return [$r1, $r2, $r3];
            },
            null,
            $pastEvents,
            [],
        );

        // Step1 and Step2 completed, only Step3 is pending
        $this->assertCount(1, $result->actions);
        $this->assertArrayHasKey(3, $result->actions);
        $this->assertSame('Step3', $result->actions[3]['name']);
    }
}
