<?php

declare(strict_types=1);

use Dapr\Mocks\ReplayHarness;
use Dapr\Mocks\TestableTaskHubGrpcWorker;
use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\NonDeterministicWorkflowException;
use Dapr\Workflow\Runtime\NonRetriableException;
use Dapr\Workflow\Runtime\OrchestrationExecutor;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\TaskFailedException;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Mocks/ReplayHarness.php';

/**
 * Activity retry policies (spec 002, B5, B6, B9 and completion criteria 2, 3 and 5).
 *
 * Each scenario asserts the emitted actions and the orchestrator-visible results on its own, then
 * runs ReplayHarness::assertReplayStable(), because a replay that agrees with itself can still
 * agree on the wrong answer. The harness timestamps lie in January 2026, far from the wall clock,
 * so any decision taken from the wall clock would show up as a wrong result.
 */
// @mago-expect lint:too-many-methods — one test per retry rule
class WorkflowActivityRetryTest extends TestCase
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    public function testSucceedsOnAttemptThreeWithOneTaskExecutionIdAndTheChainsSequenceIds(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1, 2)));

        $started = $harness->turn();
        $executionId = $started->actions[1]['taskExecutionId'];
        $this->assertMatchesRegularExpression(self::UUID_PATTERN, $executionId);
        $this->assertEquals([1 => self::attempt(1, $executionId)], $started->actions);

        // Attempt 1 fails in the turn at 00:01:00: the timer fires one second later.
        $failed = $harness->turn([ReplayHarness::failed(1, 'Boom', 'first')]);
        $this->assertEquals([2 => self::retryTimer(2, '2026-01-01T00:01:01.000+00:00', $executionId)], $failed->actions);

        $fired = $harness->turn([ReplayHarness::timerFired(2)]);
        $this->assertEquals([3 => self::attempt(3, $executionId)], $fired->actions);

        // Attempt 2 fails at 00:03:00 and the delay doubles.
        $failedAgain = $harness->turn([ReplayHarness::failed(3, 'Boom', 'second')]);
        $this->assertEquals(
            [4 => self::retryTimer(4, '2026-01-01T00:03:02.000+00:00', $executionId)],
            $failedAgain->actions,
        );

        $firedAgain = $harness->turn([ReplayHarness::timerFired(4)]);
        $this->assertEquals([5 => self::attempt(5, $executionId)], $firedAgain->actions);

        $done = $harness->turn([ReplayHarness::completed(5, 'charged')]);
        $this->assertSame(
            [6 => ['type' => 'completeOrchestration', 'taskId' => 6, 'status' => 'completed', 'result' => 'charged']],
            $done->actions,
        );
        $this->assertSame([['result', 'charged', '2026-01-01T00:05:00.000+00:00']], $harness->observed());

        $harness->assertReplayStable();
    }

    public function testHistoryCutAtEachPointOfTheChainEmitsExactlyTheNextStep(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1, 2)));
        $executionId = $harness->turn()->actions[1]['taskExecutionId'];
        $harness->turn([ReplayHarness::failed(1)]);
        $harness->turn([ReplayHarness::timerFired(2)]);
        $history = $harness->history();

        $replay = static fn(array $cut): array => new OrchestrationExecutor('replay-1', 'execution-1')
            ->execute(
                static fn(WorkflowContext $ctx, mixed $input) => self::singleCall(new RetryPolicy(5, 1, 2))(
                    $ctx,
                    $input,
                    new ArrayObject(),
                ),
                null,
                $cut,
            )
            ->actions;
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
            [2 => self::retryTimer(2, '2026-01-01T00:01:01.000+00:00', $executionId)],
            $replay($cutAfter('taskFailed', 1)),
        );
        // After timerCreated: nothing to do until the timer fires.
        $this->assertSame([], $replay($cutAfter('timerCreated', 2)));
        // After timerFired, the next attempt is still to be scheduled.
        $this->assertEquals([3 => self::attempt(3, $executionId)], $replay($cutAfter('timerFired', 2)));
        // After the next taskScheduled: nothing to do until the attempt completes.
        $this->assertSame([], $replay($cutAfter('taskScheduled', 3)));
    }

    public function testExhaustingMaxAttemptsFailsWithTheLastAttemptsException(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(2, 1)));

        $harness->turn();
        $harness->turn([ReplayHarness::failed(1, 'Boom', 'first')]);
        $harness->turn([ReplayHarness::timerFired(2)]);
        $last = $harness->turn([ReplayHarness::failed(3, 'Boom', 'second')]);

        // No third attempt and no timer: only the completion, with the second attempt's message.
        $this->assertSame([4], array_keys($last->actions));
        $this->assertSame('gave-up', $last->actions[4]['result']);
        $this->assertSame([['failed', 'Boom', 'second', '2026-01-01T00:03:00.000+00:00']], $harness->observed());

        $harness->assertReplayStable();
    }

    public function testSingleAttemptPolicyNeverRetriesOrAsksThePredicate(): void
    {
        $asked = 0;
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(1, 1, handle: static function () use (&$asked): bool {
            ++$asked;

            return true;
        })));

        $harness->turn();
        $failed = $harness->turn([ReplayHarness::failed(1)]);

        $this->assertSame('completeOrchestration', $failed->actions[2]['type']);
        $this->assertSame(0, $asked);
        $harness->assertReplayStable();
    }

    public function testPredicateStopsTheRetriesAndSeesTheAttemptsException(): void
    {
        $seen = [];
        $policy = new RetryPolicy(5, 1, handle: static function (TaskFailedException $e) use (&$seen): bool {
            $seen[] = [$e->taskName, $e->taskKind, $e->errorType, $e->errorMessage];

            return $e->errorType !== 'Fatal';
        });
        $harness = new ReplayHarness(self::singleCall($policy));

        $harness->turn();
        $retried = $harness->turn([ReplayHarness::failed(1, 'Transient', 'try again')]);
        $this->assertSame('createRetryTimer', $retried->actions[2]['type']);
        $harness->turn([ReplayHarness::timerFired(2)]);
        $stopped = $harness->turn([ReplayHarness::failed(3, 'Fatal', 'no')]);

        $this->assertSame(['completeOrchestration'], array_column($stopped->actions, 'type'));
        $this->assertSame([['failed', 'Fatal', 'no', '2026-01-01T00:03:00.000+00:00']], $harness->observed());
        $this->assertContains(['Charge', 'activity', 'Transient', 'try again'], $seen);
        $this->assertContains(['Charge', 'activity', 'Fatal', 'no'], $seen);

        $harness->assertReplayStable();
    }

    public function testNonRetriableFailureStopsTheRetriesWhateverThePolicySays(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1, handle: static fn(): bool => true)));

        $harness->turn();
        $stopped = $harness->turn([ReplayHarness::failed(1, 'App\\Declined', 'card', ['isNonRetriable' => true])]);

        $this->assertSame(['completeOrchestration'], array_column($stopped->actions, 'type'));
        $this->assertSame([['failed', 'App\\Declined', 'card', '2026-01-01T00:01:00.000+00:00']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testAReplayCheckFailureIsNeverRetried(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(5, 1)));

        $harness->turn();
        $stopped = $harness->turn([ReplayHarness::failed(1, NonDeterministicWorkflowException::class, 'mismatch')]);

        $this->assertSame(['completeOrchestration'], array_column($stopped->actions, 'type'));
        $harness->assertReplayStable();
    }

    public function testRetryTimeoutIsMeasuredInOrchestrationTimeAndAnInstantOnTheLimitStillRetries(): void
    {
        // The call is made at 00:00:00 with a 10 second window.
        $policy = new RetryPolicy(5, 1, retryTimeout: 10);

        $inside = new ReplayHarness(self::singleCall($policy));
        $inside->turn();
        $retried = $inside->turn([ReplayHarness::failed(1)], at: '2026-01-01T00:00:10.000+00:00');
        $this->assertSame(
            '2026-01-01T00:00:11.000+00:00',
            $retried->actions[2]['fireAt'],
        );
        $inside->assertReplayStable();

        $outside = new ReplayHarness(self::singleCall($policy));
        $outside->turn();
        $gaveUp = $outside->turn([ReplayHarness::failed(1)], at: '2026-01-01T00:00:10.001+00:00');
        $this->assertSame(['completeOrchestration'], array_column($gaveUp->actions, 'type'));
        $this->assertSame([['failed', 'Error', 'failed', '2026-01-01T00:00:10.001+00:00']], $outside->observed());
        $outside->assertReplayStable();
    }

    public function testRetryTimeoutWindowStartsAtTheCallNotAtTheFirstFailure(): void
    {
        // The activity is called after a 5 minute timer, so the window opens at 00:05:00.
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            yield $ctx->createTimer(300);
            try {
                return yield $ctx->callActivity('Charge', retryPolicy: new RetryPolicy(5, 1, retryTimeout: 60));
            } catch (TaskFailedException $e) {
                $seen[] = $e->errorMessage;

                return 'gave-up';
            }
        });

        $harness->turn();
        $called = $harness->turn([ReplayHarness::timerFired(1)], at: '2026-01-01T00:05:00.000+00:00');
        $this->assertSame([2], array_keys($called->actions));

        $retried = $harness->turn([ReplayHarness::failed(2)], at: '2026-01-01T00:06:00.000+00:00');
        $this->assertSame('createRetryTimer', $retried->actions[3]['type']);
        $this->assertSame('2026-01-01T00:06:01.000+00:00', $retried->actions[3]['fireAt']);

        $harness->assertReplayStable();
    }

    public function testDelaysGrowByTheCoefficientUpToTheCapAndStartFromTheFailureTurn(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(6, 1, 2, 5)));
        $harness->turn();

        // [failure turn, expected fireAt]: delays 1, 2, 4, 5 and 5 seconds.
        $failures = [
            '2026-01-01T00:10:00.000+00:00' => '2026-01-01T00:10:01.000+00:00',
            '2026-01-01T00:20:00.500+00:00' => '2026-01-01T00:20:02.500+00:00',
            '2026-01-01T00:30:00.000+00:00' => '2026-01-01T00:30:04.000+00:00',
            '2026-01-01T00:40:00.250+00:00' => '2026-01-01T00:40:05.250+00:00',
            '2026-01-01T00:50:00.000+00:00' => '2026-01-01T00:50:05.000+00:00',
        ];
        $attemptId = 1;
        foreach ($failures as $turnAt => $fireAt) {
            $timer = $harness->turn([ReplayHarness::failed($attemptId)], at: $turnAt);
            $this->assertSame($fireAt, $timer->actions[$attemptId + 1]['fireAt']);
            // The timer fires much later than the failure; the next fireAt does not depend on that.
            $firedAt = new DateTimeImmutable($turnAt)->modify('+5 minutes')->format(DATE_RFC3339_EXTENDED);
            $harness->turn([ReplayHarness::timerFired($attemptId + 1)], at: $firedAt);
            $attemptId += 2;
        }

        $harness->assertReplayStable();
    }

    public function testEveryAttemptAndRetryTimerCarryTheFirstAttemptsTaskExecutionId(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(4, 1)));
        $harness->turn();
        $harness->turn([ReplayHarness::failed(1)]);
        $harness->turn([ReplayHarness::timerFired(2)]);
        $harness->turn([ReplayHarness::failed(3)]);
        $harness->turn([ReplayHarness::timerFired(4)]);

        $scheduled = array_values(array_filter(
            $harness->history(),
            static fn(array $event): bool => $event['type'] === 'taskScheduled',
        ));
        $firstAttemptId = $scheduled[0]['taskExecutionId'];
        $this->assertSame([1, 3, 5], array_column($scheduled, 'taskId'));
        $this->assertSame([$firstAttemptId, $firstAttemptId, $firstAttemptId], array_column($scheduled, 'taskExecutionId'));

        // The ID belongs to the call. Deriving one from an attempt's own sequence ID gives another value.
        $derivedFromAttemptThree = new OrchestrationExecutor('replay-1', 'execution-1')->taskExecutionId(3);
        $this->assertNotSame($firstAttemptId, $derivedFromAttemptThree);

        // The timers' origins are the same ID. The harness records no origin, so read the actions.
        $timers = [];
        $probe = new ReplayHarness(self::singleCall(new RetryPolicy(4, 1)));
        $probe->turn();
        $timers[] = $probe->turn([ReplayHarness::failed(1)])->actions[2];
        $probe->turn([ReplayHarness::timerFired(2)]);
        $timers[] = $probe->turn([ReplayHarness::failed(3)])->actions[4];
        foreach ($timers as $timer) {
            $this->assertSame('activityRetry', $timer['origin']);
            $this->assertSame($firstAttemptId, $timer['taskExecutionId']);
            $this->assertSame('Charge-retry', $timer['name']);
        }
    }

    public function testTheTaskExecutionIdTheSidecarRecordedOnTheFirstAttemptIsKept(): void
    {
        $history = [
            ['type' => 'workflowStarted', 'timestamp' => new DateTimeImmutable('2026-01-01T00:00:00+00:00')],
            ['type' => 'executionStarted', 'name' => 'Harness'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Charge', 'taskExecutionId' => 'recorded-by-daprd'],
            ['type' => 'workflowStarted', 'timestamp' => new DateTimeImmutable('2026-01-01T00:01:00+00:00')],
            ['type' => 'taskFailed', 'taskId' => 1, 'failureDetails' => ['errorType' => 'E', 'errorMessage' => 'm']],
        ];
        $run = static fn(array $past): array => new OrchestrationExecutor('replay-1', 'execution-1')
            ->execute(
                static fn(WorkflowContext $ctx, mixed $input) => self::singleCall(new RetryPolicy(3, 1))(
                    $ctx,
                    $input,
                    new ArrayObject(),
                ),
                null,
                $past,
            )
            ->actions;

        $timer = $run($history)[2];
        $this->assertSame('activityRetry', $timer['origin']);
        $this->assertSame('recorded-by-daprd', $timer['taskExecutionId']);

        $history[] = ['type' => 'timerCreated', 'taskId' => 2];
        $history[] = ['type' => 'timerFired', 'taskId' => 2];
        $this->assertSame('recorded-by-daprd', $run($history)[3]['taskExecutionId']);

        // A later attempt that history recorded without an ID still belongs to the first attempt's chain.
        $history[] = ['type' => 'taskScheduled', 'taskId' => 3, 'name' => 'Charge', 'taskExecutionId' => ''];
        $history[] = ['type' => 'taskFailed', 'taskId' => 3, 'failureDetails' => ['errorType' => 'E', 'errorMessage' => 'm']];
        $secondTimer = $run($history)[4];
        $this->assertSame('activityRetry', $secondTimer['origin']);
        $this->assertSame('recorded-by-daprd', $secondTimer['taskExecutionId']);
    }

    public function testRetryingActivitiesInsideWhenAllWithTheFailuresInTheOrderAThenB(): void
    {
        $harness = new ReplayHarness(self::fanOut());

        $started = $harness->turn();
        $idA = $started->actions[1]['taskExecutionId'];
        $idB = $started->actions[2]['taskExecutionId'];
        $this->assertNotSame($idA, $idB);

        $this->assertEquals(
            [3 => self::retryTimer(3, '2026-01-01T00:01:01.000+00:00', $idA, 'A')],
            $harness->turn([ReplayHarness::failed(1, 'E', 'a1')])->actions,
        );
        $this->assertEquals(
            [4 => self::retryTimer(4, '2026-01-01T00:02:01.000+00:00', $idB, 'B')],
            $harness->turn([ReplayHarness::failed(2, 'E', 'b1')])->actions,
        );
        $this->assertEquals([5 => self::attempt(5, $idA, 'A', 'a')], $harness->turn([ReplayHarness::timerFired(3)])->actions);
        $this->assertEquals([6 => self::attempt(6, $idB, 'B', 'b')], $harness->turn([ReplayHarness::timerFired(4)])->actions);

        $done = $harness->turn([ReplayHarness::completed(6, 'rb'), ReplayHarness::completed(5, 'ra')]);
        $this->assertSame(['a' => 'ra', 'b' => 'rb'], $done->actions[7]['result']);

        $harness->assertReplayStable();
    }

    public function testRetryingActivitiesInsideWhenAllWithTheFailuresInTheOrderBThenA(): void
    {
        $harness = new ReplayHarness(self::fanOut());

        $started = $harness->turn();
        $idA = $started->actions[1]['taskExecutionId'];
        $idB = $started->actions[2]['taskExecutionId'];

        // B fails first, so B takes the timer ID 3 even though A comes first in the array.
        $this->assertEquals(
            [3 => self::retryTimer(3, '2026-01-01T00:01:01.000+00:00', $idB, 'B')],
            $harness->turn([ReplayHarness::failed(2, 'E', 'b1')])->actions,
        );
        $this->assertEquals(
            [4 => self::retryTimer(4, '2026-01-01T00:02:01.000+00:00', $idA, 'A')],
            $harness->turn([ReplayHarness::failed(1, 'E', 'a1')])->actions,
        );
        $this->assertEquals([5 => self::attempt(5, $idA, 'A', 'a')], $harness->turn([ReplayHarness::timerFired(4)])->actions);
        $this->assertEquals([6 => self::attempt(6, $idB, 'B', 'b')], $harness->turn([ReplayHarness::timerFired(3)])->actions);

        $done = $harness->turn([ReplayHarness::completed(5, 'ra'), ReplayHarness::completed(6, 'rb')]);
        $this->assertSame(['a' => 'ra', 'b' => 'rb'], $done->actions[7]['result']);

        $harness->assertReplayStable();
    }

    public function testBothFailuresInOneTurnAreProcessedInHistoryOrder(): void
    {
        $harness = new ReplayHarness(self::fanOut());

        $started = $harness->turn();
        $idA = $started->actions[1]['taskExecutionId'];
        $idB = $started->actions[2]['taskExecutionId'];

        $both = $harness->turn([ReplayHarness::failed(2, 'E', 'b1'), ReplayHarness::failed(1, 'E', 'a1')]);
        $this->assertEquals(
            [
                3 => self::retryTimer(3, '2026-01-01T00:01:01.000+00:00', $idB, 'B'),
                4 => self::retryTimer(4, '2026-01-01T00:01:01.000+00:00', $idA, 'A'),
            ],
            $both->actions,
        );

        $harness->assertReplayStable();
    }

    public function testWhenAllFailsFastWhenAnotherChainGivesUpWhileASiblingRetries(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A', retryPolicy: new RetryPolicy(1, 1));
            $b = $ctx->callActivity('B', retryPolicy: new RetryPolicy(3, 1));
            try {
                return yield $ctx->whenAll([$a, $b]);
            } catch (TaskFailedException $e) {
                $seen[] = [$e->taskName, $e->errorMessage];

                return 'failed';
            }
        });

        $harness->turn();
        $retrying = $harness->turn([ReplayHarness::failed(2, 'E', 'b1')]);
        $this->assertSame(['createRetryTimer'], array_column($retrying->actions, 'type'));
        $failed = $harness->turn([ReplayHarness::failed(1, 'E', 'a1')]);

        $this->assertSame(['completeOrchestration'], array_column($failed->actions, 'type'));
        $this->assertSame([['A', 'a1']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testRetryingTaskWinsWhenAnyAfterItsRetries(): void
    {
        $harness = new ReplayHarness(self::raceWithDeadline());

        $started = $harness->turn();
        $executionId = $started->actions[1]['taskExecutionId'];
        $this->assertSame([1, 2], array_keys($started->actions));

        $this->assertEquals(
            [3 => self::retryTimer(3, '2026-01-01T00:01:01.000+00:00', $executionId, 'A')],
            $harness->turn([ReplayHarness::failed(1, 'E', 'a1')])->actions,
        );
        $this->assertEquals([4 => self::attempt(4, $executionId, 'A', null)], $harness->turn([ReplayHarness::timerFired(3)])->actions);
        $done = $harness->turn([ReplayHarness::completed(4, 'ok')]);

        $this->assertSame('ok', $done->actions[5]['result']);
        $this->assertSame([['winner', 'activity', 'ok']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testRetryingLoserOfWhenAnyContinuesWhenYieldedLater(): void
    {
        $harness = new ReplayHarness(self::raceWithDeadline());

        $started = $harness->turn();
        $executionId = $started->actions[1]['taskExecutionId'];
        $harness->turn([ReplayHarness::failed(1, 'E', 'a1')]);

        // The deadline wins while A waits for its retry timer. The cleanup call takes the next ID.
        $deadline = $harness->turn([ReplayHarness::timerFired(2)]);
        $this->assertSame(['scheduleTask'], array_column($deadline->actions, 'type'));
        $this->assertSame([4], array_keys($deadline->actions));
        $this->assertSame('Cleanup', $deadline->actions[4]['name']);

        // Yielding A later advances its chain: the next attempt follows the cleanup in ID order.
        $this->assertEquals([5 => self::attempt(5, $executionId, 'A', null)], $harness->turn([ReplayHarness::timerFired(3)])->actions);
        $done = $harness->turn([ReplayHarness::completed(5, 'late')]);

        $this->assertSame('late', $done->actions[6]['result']);
        $this->assertSame([['deadline'], ['late', 'late']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testRetryingTaskThatIsNeverAwaitedMakesNoFurtherAttempts(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx) {
            $ctx->callActivity('Charge', retryPolicy: new RetryPolicy(5, 1));
            yield $ctx->createTimer(60);

            return 'done';
        });

        $harness->turn();
        $failed = $harness->turn([ReplayHarness::failed(1)]);
        $this->assertSame([], $failed->actions);

        $done = $harness->turn([ReplayHarness::timerFired(2)]);
        $this->assertSame([3], array_keys($done->actions));
        $harness->assertReplayStable();
    }

    public function testAPredicateThatThrowsFailsTheOrchestration(): void
    {
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(3, 1, handle: static function (): bool {
            throw new LogicException('impure predicate');
        })));
        $harness->turn();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('impure predicate');
        $harness->turn([ReplayHarness::failed(1)]);
    }

    public function testReplayMismatchAtTheRetryTimerSurfacesAndIsNotCaughtByTheOrchestrator(): void
    {
        // History put an activity where the retry timer belongs (sequence ID 2).
        $history = [
            ['type' => 'executionStarted', 'name' => 'Harness'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Charge'],
            ['type' => 'taskFailed', 'taskId' => 1, 'failureDetails' => ['errorType' => 'E', 'errorMessage' => 'm']],
            ['type' => 'taskScheduled', 'taskId' => 2, 'name' => 'Charge'],
        ];

        try {
            $this->executeCatchingEverything($history);
            $this->fail('The mismatch was swallowed.');
        } catch (NonDeterministicWorkflowException $e) {
            $this->assertSame(2, $e->sequenceId);
            $this->assertSame('activity', $e->recordedKind);
            $this->assertSame('timer', $e->producedKind);
        }
    }

    public function testReplayMismatchAtTheNextAttemptSurfaces(): void
    {
        // History put a timer where the next attempt belongs (sequence ID 3).
        $history = [
            ['type' => 'executionStarted', 'name' => 'Harness'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Charge'],
            ['type' => 'taskFailed', 'taskId' => 1, 'failureDetails' => ['errorType' => 'E', 'errorMessage' => 'm']],
            ['type' => 'timerCreated', 'taskId' => 2],
            ['type' => 'timerFired', 'taskId' => 2],
            ['type' => 'timerCreated', 'taskId' => 3],
        ];

        try {
            $this->executeCatchingEverything($history);
            $this->fail('The mismatch was swallowed.');
        } catch (NonDeterministicWorkflowException $e) {
            $this->assertSame(3, $e->sequenceId);
            $this->assertSame('timer', $e->recordedKind);
            $this->assertSame('activity', $e->producedKind);
        }
    }

    public function testBackoffThatOverflowsTheTimestampRangeGivesUpWithTheLastFailure(): void
    {
        // delay(2) is PHP_INT_MAX milliseconds, far beyond the last protobuf Timestamp.
        $harness = new ReplayHarness(self::singleCall(new RetryPolicy(3, 1, 1e100)));

        $harness->turn();
        $first = $harness->turn([ReplayHarness::failed(1, 'Boom', 'first')]);
        $this->assertSame('2026-01-01T00:01:01.000+00:00', $first->actions[2]['fireAt']);
        $harness->turn([ReplayHarness::timerFired(2)]);
        $second = $harness->turn([ReplayHarness::failed(3, 'Boom', 'second')]);

        $this->assertSame(['completeOrchestration'], array_column($second->actions, 'type'));
        $this->assertSame([['failed', 'Boom', 'second', '2026-01-01T00:03:00.000+00:00']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testDeadlineAtTheLastRepresentableSecondStillRetriesAndOneMillisecondPastItDoesNot(): void
    {
        $lastSecond = '9999-12-31T23:59:58.500+00:00';

        $fits = new ReplayHarness(self::singleCall(new RetryPolicy(3, 1)));
        $fits->turn();
        $retried = $fits->turn([ReplayHarness::failed(1)], at: $lastSecond);
        $this->assertSame('9999-12-31T23:59:59.500+00:00', $retried->actions[2]['fireAt']);
        $fits->assertReplayStable();

        $overflows = new ReplayHarness(self::singleCall(new RetryPolicy(3, 1.5)));
        $overflows->turn();
        $gaveUp = $overflows->turn([ReplayHarness::failed(1)], at: $lastSecond);
        $this->assertSame(['completeOrchestration'], array_column($gaveUp->actions, 'type'));
        $overflows->assertReplayStable();
    }

    public function testWorkerNeverReceivesAnUnrepresentableRetryTimer(): void
    {
        $gaveUp = $this->secondFailureResponse(new RetryPolicy(3, 1, 1e100), '2026-01-01T00:02:00Z');

        $this->assertCount(1, $gaveUp->getActions());
        $complete = $gaveUp->getActions()[0]->getCompleteWorkflow();
        $this->assertSame(Proto\OrchestrationStatus::ORCHESTRATION_STATUS_COMPLETED, $complete->getWorkflowStatus());
        $this->assertSame('"gave-up"', $complete->getResultUnwrapped());

        // The last representable second converts to a valid Timestamp.
        $lastSecond = $this->secondFailureResponse(new RetryPolicy(3, 1), '9999-12-31T23:59:58Z');
        $this->assertCount(1, $lastSecond->getActions());
        $timer = $lastSecond->getActions()[0]->getCreateTimer();
        $this->assertSame('Charge-retry', $timer->getName());
        $this->assertSame(253_402_300_799, $timer->getFireAt()->getSeconds());
    }

    public function testRetryTimerActionMapsToTheNamedTimerWithTheActivityRetryOrigin(): void
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Checkout', static fn(WorkflowContext $ctx) => yield $ctx->callActivity(
            'Charge',
            'order-1',
            retryPolicy: new RetryPolicy(3, 2),
        ));
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest($this->retryWorkItem(), $registry);

        $actions = $worker->getWorkflowResponses()[0]->getActions();
        $this->assertCount(1, $actions);
        $this->assertSame(2, $actions[0]->getId());
        $timer = $actions[0]->getCreateTimer();
        $this->assertSame('Charge-retry', $timer->getName());
        $this->assertTrue($timer->hasActivityRetry());
        $this->assertFalse($timer->hasCreateTimer());
        $this->assertFalse($timer->hasExternalEvent());
        $this->assertSame('tx-1', $timer->getActivityRetry()->getTaskExecutionId());
        // Failure delivered at 00:00:10 plus the 2 second first delay.
        $this->assertSame(strtotime('2026-01-01T00:00:12Z'), $timer->getFireAt()->getSeconds());
    }

    public function testPlainTimersKeepTheirOriginsAndGetNoName(): void
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Checkout', static function (WorkflowContext $ctx) {
            yield $ctx->createTimer(5);
        });
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest($this->checkoutStart(), $registry);

        $timer = $worker->getWorkflowResponses()[0]->getActions()[0]->getCreateTimer();
        $this->assertTrue($timer->hasCreateTimer());
        $this->assertFalse($timer->hasActivityRetry());
        $this->assertFalse($timer->hasName());
    }

    public function testNonRetriableExceptionFromAnActivityMarksTheFailureDetails(): void
    {
        $registry = new Registry();
        $registry->addNamedActivity('Stop', static function (): never {
            throw new class('no more') extends NonRetriableException {};
        });
        $registry->addNamedActivity('Plain', static function (): never {
            throw new RuntimeException('transient');
        });
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest($this->activityWorkItem('Stop'), $registry);
        $worker->processWorkItemForTest($this->activityWorkItem('Plain'), $registry);

        [$stop, $plain] = $worker->getActivityResponses();
        $this->assertTrue($stop->getFailureDetails()->getIsNonRetriable());
        $this->assertSame('no more', $stop->getFailureDetails()->getErrorMessage());
        $this->assertFalse($plain->getFailureDetails()->getIsNonRetriable());
    }

    public function testNonRetriableExceptionFromAnOrchestratorMarksTheFailureDetails(): void
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Checkout', static function (): never {
            throw new NonRetriableException('bad input');
        });
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest($this->checkoutStart(), $registry);

        $details = $worker->getWorkflowResponses()[0]->getActions()[0]->getCompleteWorkflow()->getFailureDetails();
        $this->assertTrue($details->getIsNonRetriable());
        $this->assertSame(NonRetriableException::class, $details->getErrorType());
    }

    /**
     * An orchestrator that wraps the call in `catch (\Throwable)`, run on a ready-made history.
     *
     * @param list<array<string, mixed>> $history
     */
    private function executeCatchingEverything(array $history): void
    {
        new OrchestrationExecutor('replay-1', 'execution-1')->execute(
            static function (WorkflowContext $ctx) {
                try {
                    return yield $ctx->callActivity('Charge', retryPolicy: new RetryPolicy(3, 1));
                } catch (Throwable) {
                    return 'swallowed';
                }
            },
            null,
            $history,
        );
    }

    /**
     * One retrying call to 'Charge'; records the outcome and the orchestration time it resumed at.
     *
     * @return Closure(WorkflowContext, mixed, ArrayObject): Generator
     */
    private static function singleCall(RetryPolicy $policy): Closure
    {
        return static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) use ($policy) {
            $clock = static fn(): string => $ctx->getCurrentDateTime()->format(DATE_RFC3339_EXTENDED);
            try {
                $result = yield $ctx->callActivity('Charge', ['order' => 7], retryPolicy: $policy);
                $seen[] = ['result', $result, $clock()];

                return $result;
            } catch (TaskFailedException $e) {
                $seen[] = ['failed', $e->errorType, $e->errorMessage, $clock()];

                return 'gave-up';
            }
        };
    }

    /**
     * Activities A and B, each retrying up to three times, awaited together.
     *
     * @return Closure(WorkflowContext, mixed, ArrayObject): Generator
     */
    private static function fanOut(): Closure
    {
        return static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $policy = new RetryPolicy(3, 1);
            $a = $ctx->callActivity('A', 'a', retryPolicy: $policy);
            $b = $ctx->callActivity('B', 'b', retryPolicy: $policy);

            return yield $ctx->whenAll(['a' => $a, 'b' => $b]);
        };
    }

    /**
     * A retrying activity A against a 600 second deadline. When the deadline wins, the orchestrator
     * schedules a cleanup and then waits for A.
     *
     * @return Closure(WorkflowContext, mixed, ArrayObject): Generator
     */
    private static function raceWithDeadline(): Closure
    {
        return static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A', retryPolicy: new RetryPolicy(3, 1));
            $deadline = $ctx->createTimer(600);
            $winner = yield $ctx->whenAny([$a, $deadline]);
            if ($winner === $a) {
                $seen[] = ['winner', $a->type, $a->getResult()];

                return $a->getResult();
            }

            $seen[] = ['deadline'];
            $ctx->callActivity('Cleanup');
            $late = yield $a;
            $seen[] = ['late', $late];

            return $late;
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function attempt(int $taskId, string $executionId, string $name = 'Charge', mixed $input = ['order' => 7]): array
    {
        return [
            'type' => 'scheduleTask',
            'taskId' => $taskId,
            'name' => $name,
            'input' => $input,
            'taskExecutionId' => $executionId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function retryTimer(int $taskId, string $fireAt, string $executionId, string $activity = 'Charge'): array
    {
        return [
            'type' => 'createRetryTimer',
            'taskId' => $taskId,
            'name' => $activity . '-retry',
            'fireAt' => $fireAt,
            'origin' => 'activityRetry',
            'taskExecutionId' => $executionId,
        ];
    }

    private function checkoutStart(): Proto\WorkItem
    {
        $request = new Proto\WorkflowRequest()
            ->setInstanceId('checkout-1')
            ->setExecutionIdUnwrapped('exec-1')
            ->setNewEvents([
                new Proto\HistoryEvent()->setExecutionStarted(new Proto\ExecutionStartedEvent()->setName('Checkout')),
            ]);

        return new Proto\WorkItem()
            ->setWorkflowRequest($request)
            ->setCompletionToken('token');
    }

    /**
     * 'Checkout' scheduled 'Charge' (task 1, execution ID tx-1) at 00:00:00; the attempt fails at 00:00:10.
     */
    private function retryWorkItem(): Proto\WorkItem
    {
        $at = static fn(string $time): Google\Protobuf\Timestamp => new Google\Protobuf\Timestamp()->setSeconds(
            strtotime($time),
        );
        $request = new Proto\WorkflowRequest()
            ->setInstanceId('checkout-1')
            ->setExecutionIdUnwrapped('exec-1')
            ->setPastEvents([
                new Proto\HistoryEvent()
                    ->setTimestamp($at('2026-01-01T00:00:00Z'))
                    ->setExecutionStarted(new Proto\ExecutionStartedEvent()->setName('Checkout')),
                new Proto\HistoryEvent()
                    ->setEventId(1)
                    ->setTimestamp($at('2026-01-01T00:00:00Z'))
                    ->setTaskScheduled(new Proto\TaskScheduledEvent()->setName('Charge')->setTaskExecutionId('tx-1')),
            ])
            ->setNewEvents([
                new Proto\HistoryEvent()
                    ->setTimestamp($at('2026-01-01T00:00:10Z'))
                    ->setTaskFailed(
                        new Proto\TaskFailedEvent()
                            ->setTaskScheduledId(1)
                            ->setFailureDetails(
                                new Proto\TaskFailureDetails()->setErrorType('Boom')->setErrorMessage('first'),
                            ),
                    ),
            ]);

        return new Proto\WorkItem()
            ->setWorkflowRequest($request)
            ->setCompletionToken('token');
    }

    /**
     * The worker's response when attempt 2 ('Charge', task 3) of a 'Checkout' call fails at $failedAt, after attempt 1
     * failed and its retry timer (task 2) fired in 2026. The orchestrator returns 'gave-up' if the call fails.
     */
    private function secondFailureResponse(RetryPolicy $policy, string $failedAt): Proto\WorkflowResponse
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Checkout', static function (WorkflowContext $ctx) use ($policy) {
            try {
                return yield $ctx->callActivity('Charge', retryPolicy: $policy);
            } catch (TaskFailedException) {
                return 'gave-up';
            }
        });
        $at = static fn(string $time): Google\Protobuf\Timestamp => new Google\Protobuf\Timestamp()->setSeconds(
            strtotime($time),
        );
        $event = static fn(string $time): Proto\HistoryEvent => new Proto\HistoryEvent()->setTimestamp($at($time));
        $failure = new Proto\TaskFailureDetails()->setErrorType('Boom')->setErrorMessage('failed');
        $request = new Proto\WorkflowRequest()
            ->setInstanceId('checkout-1')
            ->setExecutionIdUnwrapped('exec-1')
            ->setPastEvents([
                $event('2026-01-01T00:00:00Z')->setExecutionStarted(
                    new Proto\ExecutionStartedEvent()->setName('Checkout'),
                ),
                $event('2026-01-01T00:00:00Z')
                    ->setEventId(1)
                    ->setTaskScheduled(new Proto\TaskScheduledEvent()->setName('Charge')),
                $event('2026-01-01T00:00:10Z')->setTaskFailed(
                    new Proto\TaskFailedEvent()->setTaskScheduledId(1)->setFailureDetails($failure),
                ),
                $event('2026-01-01T00:00:10Z')->setEventId(2)->setTimerCreated(new Proto\TimerCreatedEvent()),
                $event('2026-01-01T00:01:00Z')->setTimerFired(new Proto\TimerFiredEvent()->setTimerId(2)),
                $event('2026-01-01T00:01:00Z')
                    ->setEventId(3)
                    ->setTaskScheduled(new Proto\TaskScheduledEvent()->setName('Charge')),
            ])
            ->setNewEvents([
                $event($failedAt)->setTaskFailed(
                    new Proto\TaskFailedEvent()->setTaskScheduledId(3)->setFailureDetails($failure),
                ),
            ]);
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest(
            new Proto\WorkItem()
                ->setWorkflowRequest($request)
                ->setCompletionToken('token'),
            $registry,
        );

        return $worker->getWorkflowResponses()[0];
    }

    private function activityWorkItem(string $name): Proto\WorkItem
    {
        $request = new Proto\ActivityRequest()
            ->setName($name)
            ->setTaskId(4)
            ->setWorkflowInstance(new Proto\WorkflowInstance()->setInstanceId('checkout-1'));

        return new Proto\WorkItem()
            ->setActivityRequest($request)
            ->setCompletionToken('token');
    }
}
