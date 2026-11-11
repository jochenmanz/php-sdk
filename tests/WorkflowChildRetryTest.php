<?php

declare(strict_types=1);

use Dapr\Mocks\ReplayHarness;
use Dapr\Mocks\TestableTaskHubGrpcWorker;
use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\NonDeterministicWorkflowException;
use Dapr\Workflow\Runtime\OrchestrationExecutor;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\TaskFailedException;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Mocks/ReplayHarness.php';

/**
 * Child-workflow retry policies (spec 002, B5, B7 and completion criteria 2, 3 and 5).
 *
 * Each scenario asserts the emitted actions and the orchestrator-visible results on its own, then
 * runs ReplayHarness::assertReplayStable(). The harness instance ID is 'replay-1', so a child
 * scheduled at sequence ID n gets the instance ID derived by derivedId(n).
 */
// @mago-expect lint:too-many-methods — one test per retry rule
class WorkflowChildRetryTest extends TestCase
{
    public function testSucceedsOnAttemptThreeWithADerivedIdPerAttemptAndTheFirstAttemptAsParent(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1, 2)));
        $first = self::derivedId(1);

        // The first attempt carries no retry link.
        $this->assertEquals([1 => self::attempt(1)], $harness->turn()->actions);
        $this->assertSame(
            $first,
            $harness->turn([ReplayHarness::childFailed(1, 'Boom', 'first')])->actions[2]['instanceId'],
        );

        $fired = $harness->turn([ReplayHarness::timerFired(2)]);
        $this->assertEquals([3 => self::attempt(3, parent: $first)], $fired->actions);

        // Attempt 2 fails at 00:03:00 and the delay doubles. The timer still names the first attempt.
        $failedAgain = $harness->turn([ReplayHarness::childFailed(3, 'Boom', 'second')]);
        $this->assertEquals([4 => self::retryTimer(4, '2026-01-01T00:03:02.000+00:00', $first)], $failedAgain->actions);

        // Attempt 3 links to attempt 1, not to attempt 2.
        $firedAgain = $harness->turn([ReplayHarness::timerFired(4)]);
        $this->assertEquals([5 => self::attempt(5, parent: $first)], $firedAgain->actions);
        $this->assertNotSame(self::derivedId(3), $firedAgain->actions[5]['retryParentInstanceId']);

        $done = $harness->turn([ReplayHarness::childCompleted(5, 'shipped')]);
        $this->assertSame(
            [6 => ['type' => 'completeOrchestration', 'taskId' => 6, 'status' => 'completed', 'result' => 'shipped']],
            $done->actions,
        );
        $this->assertSame([['result', 'shipped', '2026-01-01T00:05:00.000+00:00']], $harness->observed());

        $this->assertCount(3, array_unique([self::derivedId(1), self::derivedId(3), self::derivedId(5)]));
        $harness->assertReplayStable();
    }

    public function testRetryTimerIsNamedAfterTheWorkflowAndKeepsTheRetryTimerShape(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(3, 1.5)));

        $harness->turn();
        $timer = $harness->turn([ReplayHarness::childFailed(1)])->actions[2];

        $this->assertSame(
            [
                'type' => 'createRetryTimer',
                'taskId' => 2,
                'name' => 'Fulfil-retry',
                'fireAt' => '2026-01-01T00:01:01.500+00:00',
                'origin' => 'childWorkflowRetry',
                'instanceId' => self::derivedId(1),
            ],
            $timer,
        );
        $harness->assertReplayStable();
    }

    public function testExhaustingMaxAttemptsFailsWithTheLastAttemptsChildWorkflowException(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(2, 1)));

        $harness->turn();
        $harness->turn([ReplayHarness::childFailed(1, 'Boom', 'first')]);
        $harness->turn([ReplayHarness::timerFired(2)]);
        $last = $harness->turn([ReplayHarness::childFailed(3, 'Boom', 'second')]);

        $this->assertSame([4], array_keys($last->actions));
        $this->assertSame('gave-up', $last->actions[4]['result']);
        $this->assertSame(
            [['failed', 'childWorkflow', 'Fulfil', 'Boom', 'second', '2026-01-01T00:03:00.000+00:00']],
            $harness->observed(),
        );

        $harness->assertReplayStable();
    }

    public function testNonRetriableChildFailureStopsTheRetriesWhateverThePolicySays(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1, handle: static fn(): bool => true)));

        $harness->turn();
        $stopped = $harness->turn([ReplayHarness::childFailed(1, 'App\\Invalid', 'bad', ['isNonRetriable' => true])]);

        $this->assertSame(['completeOrchestration'], array_column($stopped->actions, 'type'));
        $this->assertSame(
            [['failed', 'childWorkflow', 'Fulfil', 'App\\Invalid', 'bad', '2026-01-01T00:01:00.000+00:00']],
            $harness->observed(),
        );
        $harness->assertReplayStable();
    }

    public function testAChildThatFailedItsReplayCheckIsNeverRetried(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1)));

        $harness->turn();
        $stopped = $harness->turn([ReplayHarness::childFailed(
            1,
            NonDeterministicWorkflowException::class,
            'mismatch',
        )]);

        $this->assertSame(['completeOrchestration'], array_column($stopped->actions, 'type'));
        $this->assertSame('gave-up', $stopped->actions[2]['result']);
        $harness->assertReplayStable();
    }

    public function testPredicateSeesTheChildWorkflowException(): void
    {
        $seen = [];
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(
            5,
            1,
            handle: static function (TaskFailedException $e) use (&$seen): bool {
                $seen[] = [$e->taskKind, $e->taskName, $e->errorMessage];

                return $e->errorMessage !== 'second';
            },
        )));

        $harness->turn();
        $harness->turn([ReplayHarness::childFailed(1, 'E', 'first')]);
        $harness->turn([ReplayHarness::timerFired(2)]);
        $stopped = $harness->turn([ReplayHarness::childFailed(3, 'E', 'second')]);

        $this->assertSame(['completeOrchestration'], array_column($stopped->actions, 'type'));
        // Every turn replays the earlier failures, so the predicate asks about each attempt more than once.
        $this->assertSame(
            [
                ['childWorkflow', 'Fulfil', 'first'],
                ['childWorkflow', 'Fulfil', 'second'],
            ],
            array_values(array_unique($seen, SORT_REGULAR)),
        );
        $harness->assertReplayStable();
    }

    public function testAnExplicitInstanceIdIsReusedByEveryAttemptAndNamedByTheTimer(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1), instanceId: 'fulfil-order-7'));

        $this->assertEquals([1 => self::attempt(1, instanceId: 'fulfil-order-7')], $harness->turn()->actions);

        $this->assertEquals(
            [2 => self::retryTimer(2, '2026-01-01T00:01:01.000+00:00', 'fulfil-order-7')],
            $harness->turn([ReplayHarness::childFailed(1)])->actions,
        );
        $this->assertEquals(
            [3 => self::attempt(3, parent: 'fulfil-order-7', instanceId: 'fulfil-order-7')],
            $harness->turn([ReplayHarness::timerFired(2)])->actions,
        );

        $harness->turn([ReplayHarness::childFailed(3)]);
        $this->assertEquals(
            [5 => self::attempt(5, parent: 'fulfil-order-7', instanceId: 'fulfil-order-7')],
            $harness->turn([ReplayHarness::timerFired(4)])->actions,
        );

        $harness->assertReplayStable();
    }

    public function testVersionIsCarriedOnEveryAttempt(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(3, 1), version: 'v2'));

        $this->assertSame('v2', $harness->turn()->actions[1]['version']);
        $harness->turn([ReplayHarness::childFailed(1)]);
        $this->assertSame('v2', $harness->turn([ReplayHarness::timerFired(2)])->actions[3]['version']);

        $harness->assertReplayStable();
    }

    public function testWithoutAPolicyTheActionsAreTheSameAsTheFirstAttemptOfAPolicy(): void
    {
        $plain = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            try {
                return yield $ctx->callChildWorkflow('Fulfil', ['order' => 7]);
            } catch (TaskFailedException) {
                return 'failed';
            }
        });
        $retrying = new ReplayHarness(self::singleCall(new RetryPolicy(3, 1)));

        $action = $plain->turn()->actions[1];
        $this->assertSame(
            [
                'type' => 'createChildWorkflow',
                'taskId' => 1,
                'instanceId' => self::derivedId(1),
                'name' => 'Fulfil',
                'input' => ['order' => 7],
                'version' => null,
            ],
            $action,
        );
        $this->assertSame($action, $retrying->turn()->actions[1]);

        // A failure without a policy is final.
        $done = $plain->turn([ReplayHarness::childFailed(1)]);
        $this->assertSame(['completeOrchestration'], array_column($done->actions, 'type'));
        $this->assertSame('failed', $done->actions[2]['result']);
        $plain->assertReplayStable();
    }

    public function testHistoryCutAtEachPointOfTheChainEmitsExactlyTheNextStep(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1, 2)));
        $first = self::derivedId(1);
        $harness->turn();
        $harness->turn([ReplayHarness::childFailed(1)]);
        $harness->turn([ReplayHarness::timerFired(2)]);
        $history = $harness->history();

        $replay = static fn(array $cut): array => new OrchestrationExecutor('replay-1', 'execution-1')->execute(
            static fn(WorkflowContext $ctx, mixed $input) => self::singleCall(new RetryPolicy(5, 1, 2))(
                $ctx,
                $input,
                new ArrayObject(),
            ),
            null,
            $cut,
        )->actions;
        $cutAfter = static function (string $type, int $taskId) use ($history): array {
            foreach ($history as $index => $event) {
                if ($event['type'] === $type && $event['taskId'] === $taskId) {
                    return array_slice($history, 0, $index + 1);
                }
            }
            self::fail("History has no {$type} for task {$taskId}.");
        };

        // After the failure, the timer is still to be created.
        $this->assertEquals(
            [2 => self::retryTimer(2, '2026-01-01T00:01:01.000+00:00', $first)],
            $replay($cutAfter('childWorkflowInstanceFailed', 1)),
        );
        // After timerCreated: nothing to do until the timer fires.
        $this->assertSame([], $replay($cutAfter('timerCreated', 2)));
        // After timerFired, the next attempt is still to be scheduled.
        $this->assertEquals([3 => self::attempt(3, parent: $first)], $replay($cutAfter('timerFired', 2)));
        // After the next childWorkflowInstanceCreated: nothing to do until the attempt completes.
        $this->assertSame([], $replay($cutAfter('childWorkflowInstanceCreated', 3)));
    }

    public function testRetryingChildAndRetryingActivityInsideWhenAllWithTheChildFailingFirst(): void
    {
        $harness = new ReplayHarness(self::childAndActivity());

        $started = $harness->turn();
        $child = self::derivedId(1);
        $executionId = $started->actions[2]['taskExecutionId'];
        $this->assertSame('createChildWorkflow', $started->actions[1]['type']);

        $this->assertEquals(
            [3 => self::retryTimer(3, '2026-01-01T00:01:01.000+00:00', $child)],
            $harness->turn([ReplayHarness::childFailed(1, 'E', 'c1')])->actions,
        );
        $this->assertEquals(
            [4 => self::activityTimer(4, '2026-01-01T00:02:01.000+00:00', $executionId)],
            $harness->turn([ReplayHarness::failed(2, 'E', 'a1')])->actions,
        );
        $this->assertEquals(
            [5 => self::attempt(5, parent: $child)],
            $harness->turn([ReplayHarness::timerFired(3)])->actions,
        );
        $this->assertEquals(
            [6 => self::activityAttempt(6, $executionId)],
            $harness->turn([ReplayHarness::timerFired(4)])->actions,
        );

        $done = $harness->turn([ReplayHarness::completed(6, 'receipt'), ReplayHarness::childCompleted(5, 'shipped')]);
        $this->assertSame(['child' => 'shipped', 'charge' => 'receipt'], $done->actions[7]['result']);

        $harness->assertReplayStable();
    }

    public function testRetryingChildAndRetryingActivityInsideWhenAllWithTheActivityFailingFirst(): void
    {
        $harness = new ReplayHarness(self::childAndActivity());

        $started = $harness->turn();
        $child = self::derivedId(1);
        $executionId = $started->actions[2]['taskExecutionId'];

        // The activity fails first, so it takes the timer ID 3 even though the child comes first in the array.
        $this->assertEquals(
            [3 => self::activityTimer(3, '2026-01-01T00:01:01.000+00:00', $executionId)],
            $harness->turn([ReplayHarness::failed(2, 'E', 'a1')])->actions,
        );
        $this->assertEquals(
            [4 => self::retryTimer(4, '2026-01-01T00:02:01.000+00:00', $child)],
            $harness->turn([ReplayHarness::childFailed(1, 'E', 'c1')])->actions,
        );
        $this->assertEquals(
            [5 => self::attempt(5, parent: $child)],
            $harness->turn([ReplayHarness::timerFired(4)])->actions,
        );
        $this->assertEquals(
            [6 => self::activityAttempt(6, $executionId)],
            $harness->turn([ReplayHarness::timerFired(3)])->actions,
        );

        $done = $harness->turn([ReplayHarness::childCompleted(5, 'shipped'), ReplayHarness::completed(6, 'receipt')]);
        $this->assertSame(['child' => 'shipped', 'charge' => 'receipt'], $done->actions[7]['result']);

        $harness->assertReplayStable();
    }

    public function testBothFailuresInOneTurnAreProcessedInHistoryOrder(): void
    {
        $harness = new ReplayHarness(self::childAndActivity());

        $started = $harness->turn();
        $child = self::derivedId(1);
        $executionId = $started->actions[2]['taskExecutionId'];

        $both = $harness->turn([ReplayHarness::failed(2, 'E', 'a1'), ReplayHarness::childFailed(1, 'E', 'c1')]);
        $this->assertEquals(
            [
                3 => self::activityTimer(3, '2026-01-01T00:01:01.000+00:00', $executionId),
                4 => self::retryTimer(4, '2026-01-01T00:01:01.000+00:00', $child),
            ],
            $both->actions,
        );

        $harness->assertReplayStable();
    }

    public function testRetryingChildWinsWhenAnyAfterItsRetriesWhileTheDeadlineStaysPending(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $child = $ctx->callChildWorkflow('Fulfil', ['order' => 7], retryPolicy: new RetryPolicy(3, 1));
            $deadline = $ctx->createTimer(600);
            $winner = yield $ctx->whenAny([$child, $deadline]);
            $seen[] = [$winner === $child ? 'child' : 'deadline', $winner->type];

            return $winner->getResult();
        });

        $started = $harness->turn();
        $this->assertSame(['createChildWorkflow', 'createTimer'], array_column($started->actions, 'type'));

        // The deadline is timer 2, so the retry timer takes 3 and the second attempt 4.
        $this->assertEquals(
            [3 => self::retryTimer(3, '2026-01-01T00:01:01.000+00:00', self::derivedId(1))],
            $harness->turn([ReplayHarness::childFailed(1)])->actions,
        );
        $this->assertEquals(
            [4 => self::attempt(4, parent: self::derivedId(1))],
            $harness->turn([ReplayHarness::timerFired(3)])->actions,
        );
        $done = $harness->turn([ReplayHarness::childCompleted(4, 'shipped')]);

        $this->assertSame('shipped', $done->actions[5]['result']);
        $this->assertSame([['child', 'childWorkflow']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testTwoGenerationsOfOneParentNeverShareAChildInstanceId(): void
    {
        $generations = [];
        foreach (['execution-1', 'execution-2'] as $execution) {
            $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1)), executionId: $execution);
            $first = $harness->turn()->actions[1]['instanceId'];
            $timer = $harness->turn([ReplayHarness::childFailed(1)])->actions[2];
            $second = $harness->turn([ReplayHarness::timerFired(2)])->actions[3];
            $harness->turn([ReplayHarness::childFailed(3)]);
            $third = $harness->turn([ReplayHarness::timerFired(4)])->actions[5];

            // Within a generation: the attempts differ, and the timers and links name its own first attempt.
            $this->assertSame(self::derivedId(1, execution: $execution), $first);
            $this->assertSame(self::derivedId(3, execution: $execution), $second['instanceId']);
            $this->assertSame(self::derivedId(5, execution: $execution), $third['instanceId']);
            $this->assertSame($first, $timer['instanceId']);
            $this->assertSame($first, $second['retryParentInstanceId']);
            $this->assertSame($first, $third['retryParentInstanceId']);
            $harness->assertReplayStable();

            $generations[$execution] = [$first, $second['instanceId'], $third['instanceId']];
        }

        // Sequence IDs 1, 3 and 5 repeat in the second generation, but no child ID does.
        $this->assertSame([], array_intersect(...array_values($generations)));
        $this->assertCount(6, array_unique([...$generations['execution-1'], ...$generations['execution-2']]));
    }

    public function testPlainChildInstanceIdsDifferPerGenerationToo(): void
    {
        $ids = [];
        foreach (['execution-1', 'execution-2'] as $execution) {
            $harness = new ReplayHarness(
                static fn(WorkflowContext $ctx) => yield $ctx->callChildWorkflow('Fulfil', ['order' => 7]),
                executionId: $execution,
            );
            $ids[] = $harness->turn()->actions[1]['instanceId'];
            $harness->assertReplayStable();
        }

        $this->assertSame(
            [self::derivedId(1, execution: 'execution-1'), self::derivedId(1, execution: 'execution-2')],
            $ids,
        );
    }

    public function testWithoutAnExecutionIdTheIdsKeepTheInstanceIdAndSequenceIdDerivation(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1)), executionId: '');

        $first = $harness->turn()->actions[1]['instanceId'];
        $timer = $harness->turn([ReplayHarness::childFailed(1)])->actions[2];
        $second = $harness->turn([ReplayHarness::timerFired(2)])->actions[3];

        $this->assertSame('child-' . substr(hash('sha256', 'replay-1-1'), 0, 32), $first);
        $this->assertSame('child-' . substr(hash('sha256', 'replay-1-3'), 0, 32), $second['instanceId']);
        $this->assertSame($first, $timer['instanceId']);
        $this->assertSame($first, $second['retryParentInstanceId']);
        $harness->assertReplayStable();
    }

    public function testAChildThatHistoryAlreadyHoldsKeepsItsIdAndIsNotScheduledAgain(): void
    {
        // An instance that scheduled this child before child IDs included the execution ID: the recorded ID is a
        // legacy one. Replay must neither emit the call again nor lose the child's result.
        $legacyId = 'child-' . substr(hash('sha256', 'replay-1-1'), 0, 32);
        $history = [
            ['type' => 'workflowStarted', 'timestamp' => new DateTimeImmutable('2026-01-01T00:00:00+00:00')],
            ['type' => 'executionStarted', 'name' => 'Harness'],
            ['type' => 'childWorkflowInstanceCreated', 'taskId' => 1, 'name' => 'Fulfil', 'instanceId' => $legacyId],
            ['type' => 'childWorkflowInstanceCompleted', 'taskId' => 1, 'result' => 'shipped'],
        ];

        $actions = new OrchestrationExecutor('replay-1', 'execution-1')->execute(
            static fn(WorkflowContext $ctx) => yield $ctx->callChildWorkflow('Fulfil', ['order' => 7]),
            null,
            $history,
        )->actions;

        $this->assertSame(['completeOrchestration'], array_column($actions, 'type'));
        $this->assertSame('shipped', $actions[2]['result']);
    }

    public function testRetryAttemptRecordedAsAnotherKindOfTaskIsAMismatch(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(3, 1)));
        $harness->turn();
        $harness->turn([ReplayHarness::childFailed(1)]);
        $harness->turn([ReplayHarness::timerFired(2)]);
        $history = $harness->history();
        $this->assertSame('childWorkflowInstanceCreated', $history[array_key_last($history)]['type']);
        array_pop($history);
        $history[] = ['type' => 'taskScheduled', 'taskId' => 3, 'name' => 'Fulfil', 'input' => null];

        $this->expectException(NonDeterministicWorkflowException::class);

        new OrchestrationExecutor('replay-1', 'execution-1')->execute(
            static fn(WorkflowContext $ctx, mixed $input) => self::singleCall(new RetryPolicy(3, 1))(
                $ctx,
                $input,
                new ArrayObject(),
            ),
            null,
            $history,
        );
    }

    public function testRetryTimerActionMapsToTheNamedTimerWithTheChildWorkflowRetryOrigin(): void
    {
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest($this->workItem('child-failed'), self::registry());

        $actions = $worker->getWorkflowResponses()[0]->getActions();
        $this->assertCount(1, $actions);
        $this->assertSame(2, $actions[0]->getId());
        $timer = $actions[0]->getCreateTimer();
        $this->assertSame('Fulfil-retry', $timer->getName());
        $this->assertTrue($timer->hasChildWorkflowRetry());
        $this->assertFalse($timer->hasActivityRetry());
        $this->assertFalse($timer->hasCreateTimer());
        $this->assertFalse($timer->hasExternalEvent());
        $this->assertSame(self::derivedId(1, 'checkout-1', 'exec-1'), $timer->getChildWorkflowRetry()->getInstanceId());
        // Failure delivered at 00:00:10 plus the 2 second first delay.
        $this->assertSame(strtotime('2026-01-01T00:00:12Z'), $timer->getFireAt()->getSeconds());
    }

    public function testRetryAttemptActionCarriesTheFirstAttemptsInstanceIdAsRetryParent(): void
    {
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest($this->workItem('timer-fired'), self::registry());

        $actions = $worker->getWorkflowResponses()[0]->getActions();
        $this->assertCount(1, $actions);
        $this->assertSame(3, $actions[0]->getId());
        $child = $actions[0]->getCreateChildWorkflow();
        $this->assertSame('Fulfil', $child->getName());
        $this->assertSame(self::derivedId(3, 'checkout-1', 'exec-1'), $child->getInstanceId());
        $this->assertTrue($child->hasRetryParentInstanceInfo());
        $this->assertSame(
            self::derivedId(1, 'checkout-1', 'exec-1'),
            $child->getRetryParentInstanceInfo()->getInstanceID(),
        );
    }

    public function testFirstAttemptAndPlainChildCallsCarryNoRetryParent(): void
    {
        $worker = new TestableTaskHubGrpcWorker();
        $registry = new Registry();
        $registry->addNamedOrchestrator('Checkout', static function (WorkflowContext $ctx) {
            $retrying = $ctx->callChildWorkflow('Fulfil', 'order-1', retryPolicy: new RetryPolicy(3, 2));
            $plain = $ctx->callChildWorkflow('Fulfil', 'order-2');

            return yield $ctx->whenAll([$retrying, $plain]);
        });

        $worker->processWorkItemForTest($this->workItem('first-turn'), $registry);

        $actions = $worker->getWorkflowResponses()[0]->getActions();
        $this->assertCount(2, $actions);
        foreach ($actions as $action) {
            $this->assertFalse($action->getCreateChildWorkflow()->hasRetryParentInstanceInfo());
        }
    }

    /**
     * One 'Fulfil' call (child instance derived for task 1) retrying up to three times, and its outcome.
     *
     * @return Closure(WorkflowContext, mixed, ArrayObject): Generator
     */
    private static function singleCall(
        RetryPolicy $policy,
        ?string $instanceId = null,
        ?string $version = null,
    ): Closure {
        return static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) use (
            $policy,
            $instanceId,
            $version,
        ) {
            $clock = static fn(): string => $ctx->getCurrentDateTime()->format(DATE_RFC3339_EXTENDED);
            try {
                $result = yield $ctx->callChildWorkflow(
                    'Fulfil',
                    ['order' => 7],
                    instanceId: $instanceId,
                    version: $version,
                    retryPolicy: $policy,
                );
                $seen[] = ['result', $result, $clock()];

                return $result;
            } catch (TaskFailedException $e) {
                $seen[] = ['failed', $e->taskKind, $e->taskName, $e->errorType, $e->errorMessage, $clock()];

                return 'gave-up';
            }
        };
    }

    /**
     * A retrying child workflow (task 1) and a retrying activity (task 2), awaited together.
     *
     * @return Closure(WorkflowContext, mixed, ArrayObject): Generator
     */
    private static function childAndActivity(): Closure
    {
        return static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $policy = new RetryPolicy(3, 1);
            $child = $ctx->callChildWorkflow('Fulfil', ['order' => 7], retryPolicy: $policy);
            $charge = $ctx->callActivity('Charge', 'c', retryPolicy: $policy);

            return yield $ctx->whenAll(['child' => $child, 'charge' => $charge]);
        };
    }

    /**
     * The instance ID the parent derives for the child it schedules at the given sequence ID: the
     * hash of parent instance ID, execution ID and sequence ID, NUL-separated. Without an execution
     * ID it is the hash of "<parent>-<sequence ID>".
     */
    private static function derivedId(
        int $taskId,
        string $parent = 'replay-1',
        string $execution = 'execution-1',
    ): string {
        $seed = $execution === '' ? "{$parent}-{$taskId}" : "{$parent}\0{$execution}\0{$taskId}";

        return 'child-' . substr(hash('sha256', $seed), 0, 32);
    }

    /**
     * @return array<string, mixed>
     */
    private static function attempt(int $taskId, ?string $parent = null, ?string $instanceId = null): array
    {
        return [
            'type' => 'createChildWorkflow',
            'taskId' => $taskId,
            'instanceId' => $instanceId ?? self::derivedId($taskId),
            'name' => 'Fulfil',
            'input' => ['order' => 7],
            'version' => null,
            ...($parent === null ? [] : ['retryParentInstanceId' => $parent]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function retryTimer(int $taskId, string $fireAt, string $firstInstanceId): array
    {
        return [
            'type' => 'createRetryTimer',
            'taskId' => $taskId,
            'name' => 'Fulfil-retry',
            'fireAt' => $fireAt,
            'origin' => 'childWorkflowRetry',
            'instanceId' => $firstInstanceId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function activityTimer(int $taskId, string $fireAt, string $executionId): array
    {
        return [
            'type' => 'createRetryTimer',
            'taskId' => $taskId,
            'name' => 'Charge-retry',
            'fireAt' => $fireAt,
            'origin' => 'activityRetry',
            'taskExecutionId' => $executionId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function activityAttempt(int $taskId, string $executionId): array
    {
        return [
            'type' => 'scheduleTask',
            'taskId' => $taskId,
            'name' => 'Charge',
            'input' => 'c',
            'taskExecutionId' => $executionId,
        ];
    }

    private static function registry(): Registry
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator(
            'Checkout',
            static fn(WorkflowContext $ctx) => yield $ctx->callChildWorkflow(
                'Fulfil',
                'order-1',
                retryPolicy: new RetryPolicy(3, 2),
            ),
        );

        return $registry;
    }

    /**
     * The 'checkout-1' instance's work item at one of three points:
     * - 'first-turn': the start event only;
     * - 'child-failed': the child 'Fulfil' was scheduled as task 1 at 00:00:00 and fails at 00:00:10 (new event);
     * - 'timer-fired': the retry timer 2 was created at 00:00:10 and fires at 00:01:00 (new event).
     */
    private function workItem(string $stage): Proto\WorkItem
    {
        $at =
            static fn(string $time): Proto\HistoryEvent => new Proto\HistoryEvent()->setTimestamp(new Google\Protobuf\Timestamp()->setSeconds(strtotime(
                $time,
            )));
        $started = $at('2026-01-01T00:00:00Z')
            ->setExecutionStarted(new Proto\ExecutionStartedEvent()->setName('Checkout'));
        $created = $at('2026-01-01T00:00:00Z')
            ->setEventId(1)
            ->setChildWorkflowInstanceCreated(
                new Proto\ChildWorkflowInstanceCreatedEvent()
                    ->setName('Fulfil')
                    ->setInstanceId(self::derivedId(1, 'checkout-1', 'exec-1')),
            );
        $failure = $at('2026-01-01T00:00:10Z')
            ->setChildWorkflowInstanceFailed(
                new Proto\ChildWorkflowInstanceFailedEvent()
                    ->setTaskScheduledId(1)
                    ->setFailureDetails(
                        new Proto\TaskFailureDetails()
                            ->setErrorType('Boom')
                            ->setErrorMessage('first'),
                    ),
            );
        $timerCreated = $at('2026-01-01T00:00:10Z')->setEventId(2)->setTimerCreated(new Proto\TimerCreatedEvent());
        $timerFired = $at('2026-01-01T00:01:00Z')->setTimerFired(new Proto\TimerFiredEvent()->setTimerId(2));

        [$past, $new] = match ($stage) {
            'first-turn' => [[], [$started]],
            'child-failed' => [[$started, $created], [$failure]],
            'timer-fired' => [[$started, $created, $failure, $timerCreated], [$timerFired]],
        };

        $request = new Proto\WorkflowRequest()
            ->setInstanceId('checkout-1')
            ->setExecutionIdUnwrapped('exec-1')
            ->setPastEvents($past)
            ->setNewEvents($new);

        return new Proto\WorkItem()
            ->setWorkflowRequest($request)
            ->setCompletionToken('token');
    }
}
