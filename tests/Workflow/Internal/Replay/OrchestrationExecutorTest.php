<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow\Internal\Replay;

use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Tests\DaprTests;
use Dapr\Workflow\ContinueAsNewException;
use Dapr\Workflow\ExternalEventTimeoutException;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateEventTimeout;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Action\TerminateOrchestration;
use Dapr\Workflow\Internal\Replay\OrchestrationResult;
use Dapr\Workflow\WorkflowContext;

class OrchestrationExecutorTest extends DaprTests
{
    public function testSimpleWorkflowProducesActions()
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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

    public function testTaskIdIncrementsSequentially()
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('parent-1');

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
        $this->assertNull($result->actions[1]->appId);
    }

    public function testCompletedChildWorkflowIsReplayed()
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('parent-1');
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

    public function testTheFailureOfAChildWorkflowIsThrownIntoTheWorkflow()
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('parent-1');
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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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

    public function testContinueAsNewIsTheExecutorsResult()
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                $ctx->setCustomStatus('discarded');
                $ctx->callActivity('Discarded');
                $ctx->continueAsNew(['restart' => true]);
            },
            null,
            [],
            [],
        );

        $this->assertSame([0], array_keys($result->actions));
        $this->assertInstanceOf(\Dapr\Workflow\Internal\Action\ContinueAsNew::class, $result->actions[0]);
        $this->assertSame(['restart' => true], $result->actions[0]->newInput);
        $this->assertNull($result->customStatus);
    }

    public function testContinueAsNewSwallowedByTheWorkflowStillContinuesAsNew()
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

        $result = $executor->execute(
            function (WorkflowContext $ctx) {
                try {
                    $ctx->continueAsNew(['restart' => true]);
                } catch (\RuntimeException) {
                    // user code that catches broadly
                }

                return 'finished anyway';
            },
            null,
            [],
            [],
        );

        $this->assertSame([0], array_keys($result->actions));
        $this->assertInstanceOf(\Dapr\Workflow\Internal\Action\ContinueAsNew::class, $result->actions[0]);
    }

    public function testAFailedActivityThrowsIntoTheWorkflow()
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');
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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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

    public function testScheduledButIncompleteTaskStaysPendingWithoutDuplicateAction()
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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

        (new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1'))->execute(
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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1');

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

        $suspended = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1')->execute($orchestrator, null, $past, [$completion]);
        $this->assertSame([], $suspended->actions);

        $resumed = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1')->execute(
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

        new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1')->execute($orchestrator, null, [
            ['type' => 'workflowStarted', 'timestamp' => new \DateTimeImmutable('2026-01-01T10:00:00Z')],
            ['type' => 'taskScheduled', 'taskId' => 1],
            ['type' => 'workflowStarted', 'timestamp' => new \DateTimeImmutable('2026-01-01T10:05:00Z')],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => null],
        ], []);

        $this->assertSame(['10:00', '10:05'], $times);
    }

    public function testScheduledTimeIsReplayable()
    {
        // Verify that scheduledTime from history events is used consistently
        $orchestrator = function (WorkflowContext $ctx) {
            $ts = $ctx->getCurrentDateTime();
            yield $ctx->callActivity('Log', ['time' => $ts->format('c')]);
        };

        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-scheduled-time');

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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-random');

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

        $otherExecutor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-random-other');
        $otherRun = $otherExecutor->execute($orchestrator, null, [], []);
        $otherIds = array_values($otherRun->actions)[0]->input['ids'];
        self::assertNotSame($firstIds, $otherIds);
    }

    public function testRandomIdsPreserveLegacyIdsAcrossCompletedTasks(): void
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('legacy');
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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('legacy');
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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('default');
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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-replay-flag');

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

    public function testTheTimeOfAnEventIsThatOfItsTurn(): void
    {
        $times = [];
        new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1')->execute(function (WorkflowContext $ctx) use (&$times) {
            $times[] = $ctx->getCurrentDateTime()->format('H:i');
            yield $ctx->callActivity('Step1');
            $times[] = $ctx->getCurrentDateTime()->format('H:i');
        }, null, [
            ['type' => 'executionStarted', 'timestamp' => new \DateTimeImmutable('2026-01-01T09:00:00Z')],
            ['type' => 'workflowStarted', 'timestamp' => new \DateTimeImmutable('2026-01-01T10:00:00Z')],
            ['type' => 'taskScheduled', 'taskId' => 1],
            ['type' => 'workflowStarted', 'timestamp' => new \DateTimeImmutable('2026-01-01T10:05:00Z')],
            [
                'type' => 'taskCompleted',
                'taskId' => 1,
                'result' => null,
                'timestamp' => new \DateTimeImmutable('2026-01-01T10:04:00Z'),
            ],
        ]);

        self::assertSame(['10:00', '10:05'], $times);
    }

    public function testTheFirstContinueAsNewCounts(): void
    {
        $result = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1')->execute(static function (WorkflowContext $ctx): void {
            try {
                $ctx->continueAsNew('first');
            } catch (ContinueAsNewException) {
                $ctx->continueAsNew('second');
            }
        }, null);

        self::assertSame('first', array_first($result->actions)->newInput);
    }

    public function testAnUnknownVersionOfRandomIdsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1')->execute(
            static fn(WorkflowContext $ctx): string => $ctx->getRandomId('a', version: 3),
            null,
        );
    }

    public function testAnEventTimeoutMayBeZeroButMustEndInTheRangeOfDapr(): void
    {
        $wait = static fn(int $seconds): array => new \Dapr\Tests\Mocks\ArrayHistoryExecutor('test-1')->execute(
            static function (WorkflowContext $ctx) use ($seconds) {
                yield $ctx->waitForExternalEvent('Approved', $seconds);
            },
            null,
            [['type' => 'workflowStarted', 'timestamp' => new \DateTimeImmutable('2026-01-01T10:00:00Z')]],
        )->actions;

        self::assertCount(1, $wait(0));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('outside the supported timer range');
        $wait(8_000 * 366 * 86_400);
    }
}
