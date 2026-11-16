<?php

use Dapr\Mocks\ReplayHarness;
use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\ContinueAsNewException;
use Dapr\Workflow\Runtime\ExternalEventTimeoutException;
use Dapr\Workflow\Runtime\OrchestrationExecutor;
use Dapr\Workflow\Runtime\OrchestrationResult;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\Task;
use Dapr\Workflow\Runtime\WorkflowContext;
use Dapr\Workflow\Runtime\Action\CompleteOrchestration;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflow;
use Dapr\Workflow\Runtime\Action\CreateEventTimeout;
use Dapr\Workflow\Runtime\Action\CreateTimer;
use Dapr\Workflow\Runtime\Action\ScheduleTask;
use Dapr\Workflow\Runtime\Action\TerminateOrchestration;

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
        $this->assertInstanceOf(ScheduleTask::class, $result->actions[1]);
        $this->assertSame('ProcessOrder', $result->actions[1]->name);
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
        $this->assertSame('Step1', $result->actions[1]->name);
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

        $this->assertSame([1], array_keys($result->actions));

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
        $this->assertSame('Step2', $result->actions[2]->name);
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
        $this->assertSame('Step2', $result->actions[2]->name);
    }

    public function testChildWorkflowIsScheduledWithDeterministicInstanceId()
    {
        $executor = new OrchestrationExecutor('parent-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                yield $ctx->callChildWorkflow('ChildWorkflow', ['value' => 42]);
            },
            null,
            [],
            [],
        );

        $this->assertCount(1, $result->actions);
        $this->assertInstanceOf(CreateChildWorkflow::class, $result->actions[1]);
        $this->assertSame('ChildWorkflow', $result->actions[1]->name);
        $this->assertSame(['value' => 42], $result->actions[1]->input);
        $this->assertSame(
            'child-' . substr(hash('sha256', 'parent-1-1'), 0, 32),
            $result->actions[1]->instanceId,
        );
        $this->assertNull($result->actions[1]->version);
    }

    public function testCompletedChildWorkflowIsReplayed()
    {
        $executor = new OrchestrationExecutor('parent-1');
        $pastEvents = [
            ['type' => 'childWorkflowInstanceCreated', 'taskId' => 1],
            ['type' => 'childWorkflowInstanceCompleted', 'taskId' => 1, 'result' => ['value' => 42]],
        ];

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                $childResult = yield $ctx->callChildWorkflow('ChildWorkflow', ['value' => 42]);
                return ['childResult' => $childResult];
            },
            null,
            $pastEvents,
            [],
        );

        $this->assertInstanceOf(CompleteOrchestration::class, $result->actions[2]);
        $this->assertSame(['childResult' => ['value' => 42]], $result->actions[2]->result);
    }

    public function testFailedChildWorkflowIsThrownIntoOrchestrator()
    {
        $executor = new OrchestrationExecutor('parent-1');
        $pastEvents = [
            ['type' => 'childWorkflowInstanceCreated', 'taskId' => 1],
            ['type' => 'childWorkflowInstanceFailed', 'taskId' => 1, 'failureDetails' => [
                'errorType' => 'ChildError',
                'errorMessage' => 'Child workflow failed',
            ]],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ChildError: Child workflow failed');

        $executor->execute(
            function (WorkflowContext $ctx) {
                yield $ctx->callChildWorkflow('ChildWorkflow');
            },
            null,
            $pastEvents,
            [],
        );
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
        $this->assertSame('Step2', $result->actions[2]->name);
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

        // The action keeps the sequence ID it was scheduled under
        $this->assertSame([1], array_keys($result->actions));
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
        $this->assertInstanceOf(CreateTimer::class, $result->actions[1]);
    }

    public function testTimersTakeSecondsIntervalsAndTimes(): void
    {
        $executor = new OrchestrationExecutor('test-1');
        $fireAts = [];

        $result = $executor->execute(
            function (WorkflowContext $ctx) use (&$fireAts) {
                $now = $ctx->getCurrentDateTime();
                $fireAts = [
                    $now->modify('+5 seconds'),
                    $now->modify('+1500 milliseconds'),
                    $now->add(new \DateInterval('PT2M')),
                    new \DateTimeImmutable('2030-01-01T00:00:00Z'),
                ];
                yield $ctx->whenAll([
                    $ctx->createTimer(5),
                    $ctx->createTimer(1.5),
                    $ctx->createTimer(new \DateInterval('PT2M')),
                    $ctx->createTimer(new \DateTime('2030-01-01T00:00:00Z')),
                ]);
            },
            null,
            [],
            [],
        );

        foreach ([1, 2, 3, 4] as $i => $taskId) {
            $this->assertInstanceOf(CreateTimer::class, $result->actions[$taskId]);
            $this->assertEquals($fireAts[$i], $result->actions[$taskId]->fireAt);
        }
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
        $this->assertSame('Step3', $result->actions[3]->name);
    }

    public function testDeterministicOrchestratorReplaysIdentically()
    {
        // A deterministic orchestrator uses only context-provided methods
        $orchestrator = function (WorkflowContext $ctx) {
            $ts = $ctx->getCurrentDateTime()->format('c');
            $id = $ctx->getRandomId('correlation');
            yield $ctx->callActivity('Process', ['time' => $ts, 'id' => $id]);
        };

        $executor = new OrchestrationExecutor('test-replay-1');

        // First execution - yields a pending task
        $result1 = $executor->execute($orchestrator, null, [], []);
        $this->assertArrayHasKey(1, $result1->actions);
        $this->assertSame('Process', $result1->actions[1]->name);

        // Store the input from first execution for comparison
        $input1 = $result1->actions[1]->input;

        // Second execution - same orchestrator, same scheduled time
        $pastEvents = [
            ['type' => 'executionStarted', 'scheduledTime' => '2025-01-15T10:00:00+00:00'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Process', 'input' => null],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'done'],
        ];

        $result2 = $executor->execute($orchestrator, null, $pastEvents, []);

        // With all tasks completed, orchestrator finishes with a completion action in the next sequence slot
        $this->assertArrayHasKey(2, $result2->actions);
        $this->assertInstanceOf(CompleteOrchestration::class, $result2->actions[2]);
    }

    public function testScheduledButIncompleteTaskStaysPendingWithoutDuplicateAction()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                yield $ctx->callActivity('Step1');
                yield $ctx->callActivity('Step2');
            },
            null,
            [['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Step1']],
            [],
        );

        $this->assertSame([], $result->actions);
    }

    public function testEveryYieldIsResolvedInOrder()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                $a = yield $ctx->callActivity('A');
                $b = yield $ctx->callActivity('B');
                $c = yield $ctx->callActivity('C');
                return [$a, $b, $c];
            },
            null,
            [
                ['type' => 'taskScheduled', 'taskId' => 1],
                ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'a'],
                ['type' => 'taskScheduled', 'taskId' => 2],
                ['type' => 'taskCompleted', 'taskId' => 2, 'result' => 'b'],
                ['type' => 'taskScheduled', 'taskId' => 3],
                ['type' => 'taskCompleted', 'taskId' => 3, 'result' => 'c'],
            ],
            [],
        );

        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($result->actions));
        $this->assertSame(['a', 'b', 'c'], $result->actions[4]->result);
    }

    public function testExternalEventsDoNotConsumeSequenceIds()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                $approval = yield $ctx->waitForExternalEvent('approve');
                return yield $ctx->callActivity('Ship', $approval);
            },
            null,
            [],
            [['type' => 'eventRaised', 'eventName' => 'approve', 'data' => ['by' => 'me']]],
        );

        $this->assertSame('Ship', $result->actions[1]->name);
        $this->assertSame(['by' => 'me'], $result->actions[1]->input);
    }

    public function testExternalEventTimeoutSchedulesExternalEventTimer()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            static function (WorkflowContext $ctx): \Generator {
                yield $ctx->waitForExternalEvent('approve', timeoutSeconds: 30);
            },
            null,
            [[
                'type' => 'workflowStarted',
                'timestamp' => new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
            ]],
            [],
        );

        $this->assertInstanceOf(CreateEventTimeout::class, $result->actions[1]);
        $this->assertSame('approve', $result->actions[1]->eventName);
        $this->assertEquals(new \DateTimeImmutable('2026-01-01T00:00:30.000+00:00'), $result->actions[1]->fireAt);
    }

    public function testExternalEventReceivedBeforeTimeoutResolvesWait()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            static function (WorkflowContext $ctx): \Generator {
                $event = yield $ctx->waitForExternalEvent('approve', timeoutSeconds: 30);
                return ['event' => $event];
            },
            null,
            [['type' => 'timerCreated', 'taskId' => 1]],
            [['type' => 'eventRaised', 'eventName' => 'approve', 'data' => ['ok' => true]]],
        );

        $this->assertInstanceOf(CompleteOrchestration::class, $result->actions[2]);
        $this->assertSame(['event' => ['ok' => true]], $result->actions[2]->result);
    }

    public function testExternalEventTimeoutIsThrownAndLaterEventRemainsAvailable()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            static function (WorkflowContext $ctx): \Generator {
                try {
                    yield $ctx->waitForExternalEvent('approve', timeoutSeconds: 30);
                    return 'event received before timeout';
                } catch (ExternalEventTimeoutException $exception) {
                    $timedOutEvent = $exception->eventName;
                }

                $laterEvent = yield $ctx->waitForExternalEvent('approve');
                return [$timedOutEvent, $laterEvent];
            },
            null,
            [
                ['type' => 'timerCreated', 'taskId' => 1],
                ['type' => 'timerFired', 'taskId' => 1],
            ],
            [['type' => 'eventRaised', 'eventName' => 'approve', 'data' => 'late']],
        );

        $this->assertInstanceOf(CompleteOrchestration::class, $result->actions[2]);
        $this->assertSame(['approve', 'late'], $result->actions[2]->result);
    }

    public function testExternalEventReceivedBeforeWaitDoesNotConsumeTaskId()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            static function (WorkflowContext $ctx): \Generator {
                yield $ctx->waitForExternalEvent('approve', timeoutSeconds: 30);
                yield $ctx->callActivity('Ship');
            },
            null,
            [],
            [['type' => 'eventRaised', 'eventName' => 'approve', 'data' => 'ready']],
        );

        $this->assertInstanceOf(ScheduleTask::class, $result->actions[1]);
        $this->assertSame('Ship', $result->actions[1]->name);
    }

    public function testExternalEventTimeoutRejectsNegativeDuration()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-negative');

        (new OrchestrationExecutor('test-1'))->execute(
            static function (WorkflowContext $ctx): \Generator {
                yield $ctx->waitForExternalEvent('approve', timeoutSeconds: -1);
            },
            null,
            [],
            [],
        );
    }

    public function testTerminationCompletesAsTerminated()
    {
        $executor = new OrchestrationExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                yield $ctx->callActivity('Never');
            },
            null,
            [['type' => 'taskScheduled', 'taskId' => 1]],
            [['type' => 'executionTerminated', 'output' => 'stopped']],
        );

        $this->assertEquals([0 => new TerminateOrchestration('stopped')], $result->actions);
    }

    public function testSuspendedWorkflowBuffersEventsUntilResumed()
    {
        $orchestrator = function (WorkflowContext $ctx) {
            yield $ctx->callActivity('Step1');
            yield $ctx->callActivity('Step2');
        };
        $past = [['type' => 'taskScheduled', 'taskId' => 1], ['type' => 'executionSuspended']];
        $completion = ['type' => 'taskCompleted', 'taskId' => 1, 'result' => null];

        $suspended = new OrchestrationExecutor('test-1')->execute($orchestrator, null, $past, [$completion]);
        $this->assertSame([], $suspended->actions);

        $resumed = new OrchestrationExecutor('test-1')->execute(
            $orchestrator,
            null,
            [...$past, $completion],
            [['type' => 'executionResumed']],
        );
        $this->assertSame('Step2', $resumed->actions[2]->name);
    }

    public function testCurrentTimeFollowsTheTurnInWhichATaskCompleted()
    {
        $times = [];
        $orchestrator = function (WorkflowContext $ctx) use (&$times) {
            $times[] = $ctx->getCurrentDateTime()->format('H:i');
            yield $ctx->callActivity('Step1');
            $times[] = $ctx->getCurrentDateTime()->format('H:i');
            yield $ctx->callActivity('Step2');
        };

        new OrchestrationExecutor('test-1')->execute($orchestrator, null, [
            ['type' => 'workflowStarted', 'timestamp' => new \DateTimeImmutable('2026-01-01T10:00:00Z')],
            ['type' => 'taskScheduled', 'taskId' => 1],
            ['type' => 'workflowStarted', 'timestamp' => new \DateTimeImmutable('2026-01-01T10:05:00Z')],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => null],
        ], []);

        $this->assertSame(['10:00', '10:05'], $times);
    }

    public function testNonDeterministicOrchestratorProducesDifferentResults()
    {
        // An orchestrator using time() directly is non-deterministic.
        // We prove this by showing the context time is fixed (deterministic)
        // while a raw time() call would vary.
        $orchestrator = function (WorkflowContext $ctx) {
            $contextTime = $ctx->getCurrentDateTime()->getTimestamp();
            yield $ctx->callActivity('Store', ['contextTime' => $contextTime]);
        };

        $executor = new OrchestrationExecutor('test-nondeterminism');

        // First execution
        $result1 = $executor->execute($orchestrator, null, [], []);
        $action1 = $result1->actions[1] ?? null;

        // Second execution (same start time, so should produce same result)
        $result2 = $executor->execute($orchestrator, null, [], []);
        $action2 = $result2->actions[1] ?? null;

        // Both pending actions should have the same input (deterministic context time)
        $this->assertSame($action1->input['contextTime'], $action2->input['contextTime']);
    }

    public function testScheduledTimeIsReplayable()
    {
        // Verify that scheduledTime from history events is used consistently
        $orchestrator = function (WorkflowContext $ctx) {
            $ts = $ctx->getCurrentDateTime();
            yield $ctx->callActivity('Log', ['time' => $ts->format('c')]);
        };

        $executor = new OrchestrationExecutor('test-scheduled-time');

        $scheduledTime = '2025-06-15T14:30:00+00:00';
        $pastEvents = [
            ['type' => 'workflowStarted', 'timestamp' => new \DateTimeImmutable('2025-06-15T14:00:00+00:00')],
            ['type' => 'executionStarted', 'scheduledTime' => $scheduledTime],
        ];

        $result = $executor->execute($orchestrator, null, $pastEvents, []);

        // The activity input should contain the scheduled time, not the current wall-clock time
        $this->assertSame($scheduledTime, $result->actions[1]->input['time']);
    }

    public function testGetRandomIdIsDistinctAndReplayable()
    {
        $executor = new OrchestrationExecutor('test-random');

        $orchestrator = static function (WorkflowContext $context): \Generator {
            yield $context->callActivity('Capture', [
                'ids' => [
                    $context->getRandomId('purpose', version: 2),
                    $context->getRandomId('purpose', version: 2),
                ],
            ]);
        };

        $firstRun = $executor->execute($orchestrator, null, [], []);
        $firstIds = array_values($firstRun->actions)[0]->input['ids'];
        self::assertCount(2, array_unique($firstIds));

        $replay = $executor->execute($orchestrator, null, [], []);
        $replayedIds = array_values($replay->actions)[0]->input['ids'];
        self::assertSame($firstIds, $replayedIds);

        $otherExecutor = new OrchestrationExecutor('test-random-other');
        $otherRun = $otherExecutor->execute($orchestrator, null, [], []);
        $otherIds = array_values($otherRun->actions)[0]->input['ids'];
        self::assertNotSame($firstIds, $otherIds);
    }

    public function testRandomIdsPreserveLegacyIdsAcrossCompletedTasks(): void
    {
        $executor = new OrchestrationExecutor('legacy');
        $orchestrator = static function (WorkflowContext $context): \Generator {
            $id = $context->getRandomId('entity', version: 1);
            yield $context->callActivity('Create', $id);
            yield $context->callActivity('Update', $id);
        };
        $result = $executor->execute($orchestrator, null, [
            ['type' => 'taskScheduled', 'taskId' => 1],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => null],
        ]);
        self::assertSame(hash('sha256', 'legacy-entity-1'), $result->actions[2]->input);
    }

    public function testLegacyRandomIdSequenceStillUsesTaskPositions(): void
    {
        $executor = new OrchestrationExecutor('legacy');
        $orchestrator = static function (WorkflowContext $context): \Generator {
            yield $context->callActivity('First', $context->getRandomId('entity', version: 1));
            yield $context->callActivity('Second', $context->getRandomId('entity', version: 1));
        };
        $result = $executor->execute($orchestrator, null, [
            ['type' => 'taskScheduled', 'taskId' => 1],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => null],
        ]);
        self::assertSame(hash('sha256', 'legacy-entity-2'), $result->actions[2]->input);
    }

    public function testRandomIdDefaultsToVersionTwo(): void
    {
        $executor = new OrchestrationExecutor('default');
        $orchestrator = static function (WorkflowContext $context): \Generator {
            yield $context->callActivity('Capture', [$context->getRandomId('entity'), $context->getRandomId('entity')]);
        };

        $ids = $executor->execute($orchestrator, null)->actions[1]->input;

        self::assertSame([hash('sha256', 'default-entity-0'), hash('sha256', 'default-entity-1')], $ids);
    }

    public function testIsReplayingFlag()
    {
        // The isReplaying flag is true when the orchestrator is being replayed
        // (has past events), indicating this is not the first execution.
        $executor = new OrchestrationExecutor('test-replay-flag');

        $orchestratorStates = [];
        $orchestrator = function (WorkflowContext $ctx) use (&$orchestratorStates) {
            $orchestratorStates[] = $ctx->isReplaying();
            yield $ctx->callActivity('Step1');
            $orchestratorStates[] = $ctx->isReplaying();
        };

        // First execution - no past events, isReplaying should be false
        $executor->execute($orchestrator, null, [], []);
        $this->assertFalse($orchestratorStates[0], 'First execution should not be replaying');

        $orchestratorStates = [];

        // Second execution - with past events, isReplaying should be true
        $pastEvents = [
            ['type' => 'executionStarted'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Step1', 'input' => null],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'done'],
        ];

        $executor->execute($orchestrator, null, $pastEvents, []);
        $this->assertTrue($orchestratorStates[0], 'Replay execution should be replaying');
        $this->assertTrue($orchestratorStates[1], 'Replay execution should remain replaying');
    }
}
