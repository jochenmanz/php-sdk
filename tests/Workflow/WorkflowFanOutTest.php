<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\ExternalEventTimeoutException;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateEventTimeout;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\Internal\Replay\OrchestrationResult;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Typed task failures, task handles, whenAll and whenAny (spec 002, B1 to B4).
 *
 * Every scenario runs through the replay harness. Each test asserts the emitted actions and the
 * orchestrator-visible results itself, and then proves they survive replay, because a replay
 * that agrees with itself can still agree on the wrong answer.
 */
class WorkflowFanOutTest extends TestCase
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

    public function testWhenAllReturnsResultsKeyedByInputKeysWhateverTheCompletionOrder(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $tasks = [];
            foreach (['b', 'a', 'c'] as $key) {
                $tasks[$key] = $ctx->callActivity('Ship', $key);
            }
            $results = yield $ctx->whenAll($tasks);
            $seen[] = $results;

            return $results;
        });

        $first = $harness->turn();
        $second = $harness->turn([ReplayHarness::completed(3, 'rc')]);
        $third = $harness->turn([ReplayHarness::completed(2, 'ra')]);
        $last = $harness->turn([ReplayHarness::completed(1, 'rb')]);

        $this->assertEquals(
            [
                1 => new ScheduleTask('Ship', 'b', $first->actions[1]->taskExecutionId),
                2 => new ScheduleTask('Ship', 'a', $first->actions[2]->taskExecutionId),
                3 => new ScheduleTask('Ship', 'c', $first->actions[3]->taskExecutionId),
            ],
            $first->actions,
        );
        $this->assertSame([], $second->actions);
        $this->assertSame([], $third->actions);
        $this->assertSame([4], array_keys($last->actions));
        $this->assertInstanceOf(CompleteOrchestration::class, $last->actions[4]);
        $this->assertSame(['b' => 'rb', 'a' => 'ra', 'c' => 'rc'], $last->actions[4]->result);
        $this->assertSame([['b' => 'rb', 'a' => 'ra', 'c' => 'rc']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllOverPartiallyCompletedFanOutStaysPendingAtEveryCut(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $tasks = [];
            for ($i = 1; $i <= 4; $i++) {
                $tasks[] = $ctx->callActivity('Work', $i);
            }
            $seen[] = yield $ctx->whenAll($tasks);
        });

        $started = $harness->turn();
        $partial = $harness->turn([ReplayHarness::completed(4, 'd'), ReplayHarness::completed(2, 'b')]);
        $more = $harness->turn([ReplayHarness::completed(1, 'a')]);
        $done = $harness->turn([ReplayHarness::completed(3, 'c')]);

        $this->assertCount(4, $started->actions);
        $this->assertSame([], $partial->actions);
        $this->assertSame([], $more->actions);
        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($done->actions));
        $this->assertSame([['a', 'b', 'c', 'd']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllFailsFastWithAPendingSibling(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $tasks = [$ctx->callActivity('A'), $ctx->callActivity('B'), $ctx->callActivity('C')];
            try {
                yield $ctx->whenAll($tasks);
            } catch (TaskFailedException $e) {
                $seen[] = [$e->taskName, $e->errorType];
            }

            return 'recovered';
        });

        $harness->turn();
        $harness->turn([ReplayHarness::completed(3, 'c')]);
        $failed = $harness->turn([ReplayHarness::failed(2, 'BFailed', 'no')]);

        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($failed->actions));
        $this->assertSame('recovered', $failed->actions[4]->result);
        $this->assertSame([['B', 'BFailed']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllFailsWithTheEarliestFailureInHistoryOrderNotArrayOrder(): void
    {
        $failing = static function (string $first, string $second): ReplayHarness {
            $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
                try {
                    yield $ctx->whenAll([$ctx->callActivity('A'), $ctx->callActivity('B')]);
                } catch (TaskFailedException $e) {
                    $seen[] = $e->errorType;
                }
            });
            $harness->turn();
            $failures = ['A' => ReplayHarness::failed(1, 'FailA'), 'B' => ReplayHarness::failed(2, 'FailB')];
            $harness->turn([$failures[$first], $failures[$second]]);

            return $harness;
        };

        $bFirst = $failing('B', 'A');
        $aFirst = $failing('A', 'B');

        $this->assertSame(['FailB'], $bFirst->observed());
        $this->assertSame(['FailA'], $aFirst->observed());
        $bFirst->assertReplayStable();
        $aFirst->assertReplayStable();
    }

    public function testWhenAllIgnoresASiblingThatCompletesAfterTheFailure(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $slow = $ctx->callActivity('Slow');
            $bad = $ctx->callActivity('Bad');
            try {
                yield $ctx->whenAll([$slow, $bad]);
            } catch (TaskFailedException $e) {
                $seen[] = 'failed:' . $e->taskName;
            }
            $seen[] = yield $ctx->callActivity('Recover');
        });

        $harness->turn();
        $failed = $harness->turn([ReplayHarness::failed(2)]);
        $late = $harness->turn([ReplayHarness::completed(1, 'late')]);
        $done = $harness->turn([ReplayHarness::completed(3, 'recovered')]);

        $this->assertSame('Recover', $failed->actions[3]->name);
        $this->assertSame([], $late->actions);
        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($done->actions));
        $this->assertSame(['failed:Bad', 'recovered'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllRethrowsAnEventWaitTimeoutUnchanged(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            try {
                yield $ctx->whenAll([$ctx->waitForExternalEvent('go', 30), $ctx->callActivity('Work')]);
            } catch (ExternalEventTimeoutException $e) {
                $seen[] = $e->eventName;
            }
        });

        $started = $harness->turn();
        $harness->turn([ReplayHarness::timerFired(1)]);

        $this->assertSame([CreateEventTimeout::class, ScheduleTask::class], ReplayHarness::actionClasses($started->actions));
        $this->assertSame(['go'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllOfNothingResolvesImmediately(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $seen[] = yield $ctx->whenAll([]);

            return 'done';
        });

        $result = $harness->turn();

        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($result->actions));
        $this->assertSame([1], array_keys($result->actions));
        $this->assertSame([[]], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllMixesEveryTaskKind(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $results = yield $ctx->whenAll([
                'activity' => $ctx->callActivity('Work'),
                'child' => $ctx->callChildWorkflow('Sub'),
                'timer' => $ctx->createTimer(10),
                'event' => $ctx->waitForExternalEvent('go', 60),
            ]);
            $seen[] = $results;
        });

        $started = $harness->turn();
        $harness->turn([ReplayHarness::eventRaised('go', 'e'), ReplayHarness::childCompleted(2, 'c')]);
        $harness->turn([ReplayHarness::timerFired(3), ReplayHarness::completed(1, 'a')]);

        $this->assertSame(
            [ScheduleTask::class, CreateChildWorkflow::class, CreateTimer::class, CreateEventTimeout::class],
            ReplayHarness::actionClasses($started->actions),
        );
        $this->assertSame([['activity' => 'a', 'child' => 'c', 'timer' => null, 'event' => 'e']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAnyReturnsTheWinningTaskForEachKindOfWinner(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $approval = $ctx->waitForExternalEvent('approved');
            $deadline = $ctx->createTimer(3600);
            $work = $ctx->callActivity('Work');

            $winner = yield $ctx->whenAny([$approval, $deadline, $work]);

            $kind = match ($winner) {
                $approval => 'event',
                $deadline => 'timer',
                default => 'activity',
            };
            $seen[] = [$kind, $winner->getResult()];
        };
        $scenarios = [
            'event' => [ReplayHarness::eventRaised('approved', 'yes')],
            'timer' => [ReplayHarness::timerFired(1)],
            'activity' => [ReplayHarness::completed(2, 'done')],
        ];
        $expected = ['event' => 'yes', 'timer' => null, 'activity' => 'done'];

        foreach ($scenarios as $winnerKind => $events) {
            $harness = new ReplayHarness($orchestrator);
            $started = $harness->turn();
            $harness->turn($events);

            $this->assertSame([CreateTimer::class, ScheduleTask::class], ReplayHarness::actionClasses($started->actions), $winnerKind);
            $this->assertEquals(new DateTimeImmutable('2026-01-01T01:00:00.000+00:00'), $started->actions[1]->fireAt, $winnerKind);
            $this->assertSame([[$winnerKind, $expected[$winnerKind]]], $harness->observed(), $winnerKind);
            $harness->assertReplayStable();
        }
    }

    public function testWhenAnyNeverThrowsAFailedWinnersExceptionUntilGetResult(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');

            $winner = yield $ctx->whenAny([$a, $b]);

            $seen[] = [$winner === $a, $winner->isFailed()];
            try {
                $winner->getResult();
            } catch (TaskFailedException $e) {
                $seen[] = $e->errorType;
            }
        });

        $harness->turn();
        $result = $harness->turn([ReplayHarness::failed(1, 'AFailed'), ReplayHarness::completed(2, 'b')]);

        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($result->actions));
        $this->assertSame([[true, true], 'AFailed'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAnyLoserCanBeYieldedLater(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            $c = $ctx->callActivity('C');

            $winner = yield $ctx->whenAny([$a, $b]);
            $seen[] = $winner === $a ? 'a-won' : 'b-won';
            $seen[] = yield $b;
            $seen[] = yield $c;
        });

        $harness->turn();
        $harness->turn([ReplayHarness::completed(1, 'a'), ReplayHarness::completed(2, 'b')]);
        $this->assertSame(['a-won', 'b'], $harness->observed());

        $harness->turn([ReplayHarness::completed(3, 'c')]);
        $this->assertSame(['a-won', 'b', 'c'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAnyLoserThatIsStillPendingContinuesWhenYieldedLater(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');

            yield $ctx->whenAny([$a, $b]);
            $seen[] = yield $b;
        });

        $harness->turn();
        $winnerTurn = $harness->turn([ReplayHarness::completed(1)]);
        $loserTurn = $harness->turn([ReplayHarness::completed(2, 'late')]);

        $this->assertSame([], $winnerTurn->actions);
        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($loserTurn->actions));
        $this->assertSame(['late'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAnyLoserDoesNotConsumeItsEventFromALaterWait(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $event = $ctx->waitForExternalEvent('go');
            $work = $ctx->callActivity('Work');

            $winner = yield $ctx->whenAny([$event, $work]);
            $seen[] = $winner === $work ? 'work' : 'event';
            $seen[] = yield $ctx->waitForExternalEvent('go');
        };

        // The activity completes before the event is raised, so the first wait loses and the event is still free.
        $activityFirst = new ReplayHarness($orchestrator);
        $activityFirst->turn();
        $activityFirst->turn([ReplayHarness::completed(1), ReplayHarness::eventRaised('go', 'e')]);
        $this->assertSame(['work', 'e'], $activityFirst->observed());
        $activityFirst->assertReplayStable();

        // The event comes first, so the first wait wins and consumes it. The later wait stays pending.
        $eventFirst = new ReplayHarness($orchestrator);
        $eventFirst->turn();
        $result = $eventFirst->turn([ReplayHarness::eventRaised('go', 'e'), ReplayHarness::completed(1)]);
        $this->assertSame([], $result->actions);
        $this->assertSame(['event'], $eventFirst->observed());
        $eventFirst->assertReplayStable();
    }

    public function testEventRaisedBeforeTheCompositeWasCreatedResolvesIt(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            yield $ctx->callActivity('Prepare');

            $approval = $ctx->waitForExternalEvent('approved');
            $deadline = $ctx->createTimer(3600);
            $winner = yield $ctx->whenAny([$approval, $deadline]);

            $seen[] = [$winner === $approval, $winner->getResult()];
        });

        $harness->turn();
        $harness->turn([ReplayHarness::eventRaised('approved', 'early')]);
        $resumed = $harness->turn([ReplayHarness::completed(1)]);

        $this->assertSame([CreateTimer::class, CompleteOrchestration::class], ReplayHarness::actionClasses($resumed->actions));
        $this->assertSame([2, 3], array_keys($resumed->actions));
        $this->assertSame([[true, 'early']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testTwoWaitsForOneEventNameInOneCompositeClaimEventsInChildOrder(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $seen[] = yield $ctx->whenAll([
                'first' => $ctx->waitForExternalEvent('go'),
                'second' => $ctx->waitForExternalEvent('go'),
            ]);
        });

        $harness->turn();
        $one = $harness->turn([ReplayHarness::eventRaised('go', 'e1')]);
        $this->assertSame([], $one->actions);
        $this->assertSame([], $harness->observed());

        $two = $harness->turn([ReplayHarness::eventRaised('go', 'e2')]);
        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($two->actions));
        $this->assertSame([['first' => 'e1', 'second' => 'e2']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAnyOverTwoWaitsForOneEventNameGivesTheEventToTheFirstWaitOnly(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->waitForExternalEvent('go');
            $b = $ctx->waitForExternalEvent('go');

            $winner = yield $ctx->whenAny([$a, $b]);
            $seen[] = [$winner === $a, $winner->getResult()];
            $seen[] = yield $b;
        });

        $harness->turn();
        $harness->turn([ReplayHarness::eventRaised('go', 'e1')]);
        $this->assertSame([[true, 'e1']], $harness->observed());

        $harness->turn([ReplayHarness::eventRaised('go', 'e2')]);
        $this->assertSame([[true, 'e1'], 'e2'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testNestedWhenAllInsideWhenAnyResolvesWhenTheInnerOneFinishesFirst(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            $timer = $ctx->createTimer(60);
            $both = $ctx->whenAll([$a, $b]);

            $winner = yield $ctx->whenAny([$both, $timer]);

            $seen[] = $winner === $both ? ['both', $winner->getResult()] : ['timer'];
        };

        $inner = new ReplayHarness($orchestrator);
        $inner->turn();
        $half = $inner->turn([ReplayHarness::completed(1, 'a')]);
        $inner->turn([ReplayHarness::completed(2, 'b')]);
        $this->assertSame([], $half->actions);
        $this->assertSame([['both', ['a', 'b']]], $inner->observed());
        $inner->assertReplayStable();

        $timer = new ReplayHarness($orchestrator);
        $timer->turn();
        $timer->turn([ReplayHarness::completed(1, 'a')]);
        $timer->turn([ReplayHarness::timerFired(3)]);
        $this->assertSame([['timer']], $timer->observed());
        $timer->assertReplayStable();
    }

    public function testWhenAnyTieBetweenATaskAndACompositeWrappingItGoesToTheEarlierInputPosition(): void
    {
        // The input order of the two overlapping children, as indexes into [task, wrapper].
        $scenarios = ['task first' => [[0, 1], 'task'], 'wrapper first' => [[1, 0], 'wrapper']];

        foreach ($scenarios as $label => [$order, $expected]) {
            $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) use (
                $order,
            ) {
                $a = $ctx->callActivity('A');
                $wrapped = $ctx->whenAll([$a]);
                $children = [$a, $wrapped];

                $winner = yield $ctx->whenAny([$children[$order[0]], $children[$order[1]]]);

                $seen[] = match ($winner) {
                    $a => 'task',
                    $wrapped => 'wrapper',
                    default => 'other',
                };
            });
            $harness->turn();
            $harness->turn([ReplayHarness::completed(1, 'a')]);

            $this->assertSame([$expected], $harness->observed(), $label);
            $harness->assertReplayStable();
        }
    }

    public function testWhenAllFailureThroughAnOverlappingCompositeIsTheSameExceptionInstance(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $wrapped = $ctx->whenAll([$a]);

            try {
                yield $ctx->whenAll([$wrapped, $a]);
            } catch (TaskFailedException $e) {
                $seen[] = [$e->errorType, $e === $a->getException(), $e === $wrapped->getException()];
            }
        });

        $harness->turn();
        $harness->turn([ReplayHarness::failed(1, 'AFailed')]);

        $this->assertSame([['AFailed', true, true]], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testNestedWhenAnyInsideWhenAllYieldsTheInnerWinnerTask(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            $c = $ctx->callActivity('C');

            $results = yield $ctx->whenAll([$ctx->whenAny([$a, $b]), $c]);

            $seen[] = [$results[0] === $b, $results[0]->getResult(), $results[1]];
        });

        $harness->turn();
        $harness->turn([ReplayHarness::completed(3, 'c')]);
        $harness->turn([ReplayHarness::completed(2, 'b')]);

        $this->assertSame([[true, 'b', 'c']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testCompositeOrdersAnAlreadyResolvedChildAgainstTheRestByHistoryPosition(): void
    {
        // B failed first and A second. A is yielded (and caught) on its own before the composites
        // see it, so it is already resolved when they are built, but it is not the earliest in history.
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            try {
                yield $a;
            } catch (TaskFailedException $e) {
                $seen[] = $e->errorType;
            }

            try {
                yield $ctx->whenAll([$a, $b]);
            } catch (TaskFailedException $e) {
                $seen[] = 'all:' . $e->errorType;
            }

            $winner = yield $ctx->whenAny([$a, $b]);
            $seen[] = 'any:' . ($winner === $b ? 'b' : 'a');
        };
        $harness = new ReplayHarness($orchestrator);

        $harness->turn();
        $harness->turn([ReplayHarness::failed(2, 'FailB'), ReplayHarness::failed(1, 'FailA')]);

        $this->assertSame(['FailA', 'all:FailB', 'any:b'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testAYieldedTaskThatIsOutsideTheCompositeDoesNotHoldItBack(): void
    {
        // Only the yielded tree is advanced: a pending activity elsewhere does not block the composite.
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $unrelated = $ctx->callActivity('Unrelated');
            $a = $ctx->callActivity('A');

            $seen[] = yield $ctx->whenAll([$a]);
            $seen[] = $unrelated->isCompleted();
        });

        $harness->turn();
        $harness->turn([ReplayHarness::completed(2, 'a')]);

        $this->assertSame([['a'], false], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testClockAndReplayFlagAfterACompositeFollowTheResolvingEvent(): void
    {
        $times = [];
        $flags = [];
        $orchestrator = static function (WorkflowContext $ctx) use (&$times, &$flags) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');

            yield $ctx->whenAny([$a, $b]);
            $times['any'] = $ctx->getCurrentDateTime()->format('H:i');
            $flags['any'] = $ctx->isReplaying();

            yield $ctx->whenAll([$a, $b]);
            $times['all'] = $ctx->getCurrentDateTime()->format('H:i');
            $flags['all'] = $ctx->isReplaying();

            // A is older than the clock now. Yielding a resolved task again is not a new resumption.
            yield $a;
            $times['again'] = $ctx->getCurrentDateTime()->format('H:i');
            $flags['again'] = $ctx->isReplaying();
        };
        $at = static fn(string $time): array => [
            'type' => 'workflowStarted',
            'timestamp' => new DateTimeImmutable("2026-01-01T{$time}:00Z"),
        ];
        $past = [
            $at('10:00'),
            ['type' => 'executionStarted', 'name' => 'W'],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'A'],
            ['type' => 'taskScheduled', 'taskId' => 2, 'name' => 'B'],
            $at('10:05'),
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'a'],
        ];

        // B completes in a new turn: whenAny resolved on the replayed event, whenAll on the new one.
        new \Dapr\Tests\Mocks\ArrayHistoryExecutor('clock-1')->execute($orchestrator, null, $past, [
            $at('10:09'),
            ['type' => 'taskCompleted', 'taskId' => 2, 'result' => 'b'],
        ]);

        $this->assertSame(['any' => '10:05', 'all' => '10:09', 'again' => '10:09'], $times);
        $this->assertSame(['any' => true, 'all' => false, 'again' => false], $flags);
    }

    /**
     * @return iterable<string, array{callable, string}>
     */
    public static function invalidCompositeArguments(): iterable
    {
        yield 'empty whenAny' => [static fn(WorkflowContext $ctx) => $ctx->whenAny([]), 'whenAny'];
        yield 'whenAll with non-task' => [static fn(WorkflowContext $ctx) => $ctx->whenAll(['x']), 'Task'];
        yield 'whenAny with non-task' => [
            static fn(WorkflowContext $ctx) => $ctx->whenAny([$ctx->callActivity('A'), 42]),
            'Task',
        ];
        yield 'whenAll with duplicate task' => [
            static function (WorkflowContext $ctx) {
                $task = $ctx->callActivity('A');

                return $ctx->whenAll([$task, $task]);
            },
            'twice',
        ];
        yield 'whenAny with duplicate task' => [
            static function (WorkflowContext $ctx) {
                $task = $ctx->createTimer(5);

                return $ctx->whenAny(['a' => $task, 'b' => $task]);
            },
            'twice',
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCompositeArguments')]
    public function testInvalidCompositeArgumentsThrowAtTheCall(callable $build, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new \Dapr\Tests\Mocks\ArrayHistoryExecutor('invalid-1')->execute(static function (WorkflowContext $ctx) use ($build) {
            $build($ctx);
            yield $ctx->createTimer(1);
        }, null);
    }

    public function testCompositesAllocateNoSequenceIds(): void
    {
        $result = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('ids-1')->execute(static function (WorkflowContext $ctx) {
            $a = $ctx->callActivity('A');
            $ctx->whenAll([$a, $ctx->whenAny([$a])]);
            $ctx->whenAny([$ctx->whenAll([])]);
            yield $ctx->callActivity('B');
        }, null);

        $this->assertSame([1, 2], array_keys($result->actions));
    }

    public function testEarlyEventBeforeATimedWaitFollowedByATaskReplaysStably(): void
    {
        $orchestrator = $this->prepareWaitFinish();
        $harness = new ReplayHarness($orchestrator);

        $started = $harness->turn();
        $early = $harness->turn([ReplayHarness::eventRaised('approved', 'yes')]);
        $reached = $harness->turn([ReplayHarness::completed(1)]);
        $finished = $harness->turn([ReplayHarness::completed(2, 'shipped')]);

        $this->assertSame([ScheduleTask::class], ReplayHarness::actionClasses($started->actions));
        $this->assertSame([], $early->actions);
        // The event is already in history when the wait is reached: no timeout timer, Finish takes ID 2.
        $this->assertSame([2], array_keys($reached->actions));
        $this->assertInstanceOf(ScheduleTask::class, $reached->actions[2]);
        $this->assertSame('Finish', $reached->actions[2]->name);
        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($finished->actions));
        $this->assertSame(['yes', 'shipped'], $harness->observed());
        $harness->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testEventRaisedInTheTurnThatResumedTheOrchestratorIsEarly(): void
    {
        $orchestrator = $this->prepareWaitFinish();
        $harness = new ReplayHarness($orchestrator);

        $harness->turn();
        $reached = $harness->turn([ReplayHarness::completed(1), ReplayHarness::eventRaised('approved', 'yes')]);
        $harness->turn([ReplayHarness::completed(2, 'shipped')]);

        $this->assertSame([2], array_keys($reached->actions));
        $this->assertSame('Finish', $reached->actions[2]->name);
        $this->assertSame(['yes', 'shipped'], $harness->observed());
        $harness->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testEventRaisedWithTheStartOfTheOrchestrationIsEarly(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $seen[] = yield $ctx->waitForExternalEvent('approved', 60);
            $seen[] = yield $ctx->callActivity('Finish');
        };
        $harness = new ReplayHarness($orchestrator);

        $started = $harness->turn([ReplayHarness::eventRaised('approved', 'yes')]);
        $harness->turn([ReplayHarness::completed(1, 'shipped')]);

        $this->assertSame([1], array_keys($started->actions));
        $this->assertSame('Finish', $started->actions[1]->name);
        $this->assertSame(['yes', 'shipped'], $harness->observed());
        $harness->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testEventRaisedAfterTheWaitWasReachedDoesNotTurnItIntoAnEarlyOne(): void
    {
        $orchestrator = $this->prepareWaitFinish();
        $harness = new ReplayHarness($orchestrator);

        $harness->turn();
        $reached = $harness->turn([ReplayHarness::completed(1)]);
        $raised = $harness->turn([ReplayHarness::eventRaised('approved', 'yes')]);
        $harness->turn([ReplayHarness::completed(3, 'shipped')]);

        $this->assertSame([2], array_keys($reached->actions));
        $this->assertInstanceOf(CreateEventTimeout::class, $reached->actions[2]);
        // Reached in the second turn (00:01), so the 60 second timeout fires at 00:02.
        $this->assertEquals(new \DateTimeImmutable('2026-01-01T00:02:00.000+00:00'), $reached->actions[2]->fireAt);
        $this->assertSame([3], array_keys($raised->actions));
        $this->assertSame('Finish', $raised->actions[3]->name);
        $this->assertSame(['yes', 'shipped'], $harness->observed());
        $harness->assertReplayStable();
        // The late event sits in the full history, yet the wait must keep the timer it was created with.
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testTimedWaitKeepsItsTimerWhenTheEventArrivesInALaterDelivery(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $seen[] = yield $ctx->waitForExternalEvent('go', 60);
            $seen[] = yield $ctx->callActivity('Next');
        };
        $harness = new ReplayHarness($orchestrator);

        $started = $harness->turn();
        $raised = $harness->turn([ReplayHarness::eventRaised('go', 'now')]);
        $finished = $harness->turn([ReplayHarness::completed(2, 'next')]);

        // The wait was reached before the event existed, so it owns timer 1 and Next takes ID 2.
        $this->assertSame([CreateEventTimeout::class], ReplayHarness::actionClasses($started->actions));
        $this->assertSame([1], array_keys($started->actions));
        $this->assertSame([2], array_keys($raised->actions));
        $this->assertSame('Next', $raised->actions[2]->name);
        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($finished->actions));
        $this->assertSame(['now', 'next'], $harness->observed());
        $harness->assertReplayStable();
        // Without delivery markers the three deliveries are indistinguishable, yet the recorded timer settles it.
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testEarlyWaitFollowedByAUserTimerDoesNotMistakeTheTimerForItsOwn(): void
    {
        // Timer 2 is a createTimer() call, recorded after the event. It must not be read as the wait's timeout.
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            yield $ctx->callActivity('Prepare');
            $seen[] = yield $ctx->waitForExternalEvent('approved', 60);
            yield $ctx->createTimer(10);
            $seen[] = 'timer fired';
        };
        $harness = new ReplayHarness($orchestrator);

        $harness->turn();
        $harness->turn([ReplayHarness::eventRaised('approved', 'yes')]);
        $reached = $harness->turn([ReplayHarness::completed(1)]);
        $harness->turn([ReplayHarness::timerFired(2)]);

        $this->assertSame([2], array_keys($reached->actions));
        $this->assertInstanceOf(CreateTimer::class, $reached->actions[2]);
        $this->assertSame(['yes', 'timer fired'], $harness->observed());
        $harness->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testSeveralDeliveryMarkersInOneDeliveryStillMakeAnEventInThatDeliveryEarly(): void
    {
        $orchestrator = $this->prepareWaitFinish();
        $harness = new ReplayHarness($orchestrator);
        $marker = static fn(string $at): array => [
            'type' => 'workflowStarted',
            'timestamp' => new DateTimeImmutable($at),
        ];

        $harness->turn();
        $reached = $harness->turn([
            $marker('2026-01-01T00:01:10+00:00'),
            ReplayHarness::completed(1),
            $marker('2026-01-01T00:01:20+00:00'),
            ReplayHarness::eventRaised('approved', 'yes'),
        ]);
        $harness->turn([ReplayHarness::completed(2, 'shipped')]);

        $this->assertSame([2], array_keys($reached->actions));
        $this->assertSame('Finish', $reached->actions[2]->name);
        $this->assertSame(['yes', 'shipped'], $harness->observed());
        $harness->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testSeveralDeliveryMarkersBeforeALateEventDoNotMakeItEarly(): void
    {
        $orchestrator = $this->prepareWaitFinish();
        $harness = new ReplayHarness($orchestrator);
        $marker = static fn(string $at): array => [
            'type' => 'workflowStarted',
            'timestamp' => new DateTimeImmutable($at),
        ];

        $harness->turn();
        $reached = $harness->turn([ReplayHarness::completed(1)]);
        $raised = $harness->turn([
            $marker('2026-01-01T00:02:10+00:00'),
            $marker('2026-01-01T00:02:20+00:00'),
            ReplayHarness::eventRaised('approved', 'yes'),
        ]);
        $harness->turn([ReplayHarness::completed(3, 'shipped')]);

        $this->assertInstanceOf(CreateEventTimeout::class, $reached->actions[2]);
        $this->assertSame([3], array_keys($raised->actions));
        $this->assertSame('Finish', $raised->actions[3]->name);
        $this->assertSame(['yes', 'shipped'], $harness->observed());
        $harness->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testContinuingAsNewAfterAnEarlyTimedWaitReplaysStably(): void
    {
        $orchestrator = $this->twoGenerationsWithTimedWaits();
        $first = new ReplayHarness($orchestrator, ['generation' => 0]);
        $first->turn();
        $first->turn([ReplayHarness::eventRaised('approved', 'first')]);
        $reached = $first->turn([ReplayHarness::completed(1)]);
        $this->assertSame([2], array_keys($reached->actions));
        $this->assertSame('Finish', $reached->actions[2]->name);
        $continued = $first->turn([ReplayHarness::completed(2)]);
        $this->assertSame([ContinueAsNew::class], ReplayHarness::actionClasses($continued->actions));
        $this->assertSame(['generation' => 1], $continued->actions[0]->newInput);
        $first->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $first, ['generation' => 0]);
    }

    public function testNewGenerationConsumesACarriedOverEventWithoutATimer(): void
    {
        // The new generation reuses IDs 1 and 2. Its carried-over event arrives with its first delivery.
        $orchestrator = $this->twoGenerationsWithTimedWaits();
        $carried = new ReplayHarness($orchestrator, ['generation' => 1]);
        $started = $carried->turn([ReplayHarness::eventRaised('approved', 'carried')]);
        $carried->turn([ReplayHarness::completed(1, 'second')]);
        $this->assertSame([1], array_keys($started->actions));
        $this->assertSame('Second', $started->actions[1]->name);
        $this->assertSame(['carried', 'second'], $carried->observed());
        $carried->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $carried, ['generation' => 1]);
    }

    public function testNewGenerationWithoutACarriedOverEventKeepsItsTimerWhenTheEventComesLater(): void
    {
        $orchestrator = $this->twoGenerationsWithTimedWaits();
        $waiting = new ReplayHarness($orchestrator, ['generation' => 1]);
        $timed = $waiting->turn();
        $raised = $waiting->turn([ReplayHarness::eventRaised('approved', 'later')]);
        $waiting->turn([ReplayHarness::completed(2, 'second')]);
        $this->assertSame([CreateEventTimeout::class], ReplayHarness::actionClasses($timed->actions));
        $this->assertSame([2], array_keys($raised->actions));
        $this->assertSame(['later', 'second'], $waiting->observed());
        $waiting->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $waiting, ['generation' => 1]);
    }

    public function testEventsBufferedWhileSuspendedAreEarlyForAWaitReachedOnResume(): void
    {
        $orchestrator = $this->prepareWaitFinish();
        $harness = new ReplayHarness($orchestrator);

        $harness->turn();
        $suspended = $harness->turn([ReplayHarness::suspended(), ReplayHarness::completed(1)]);
        $buffered = $harness->turn([ReplayHarness::eventRaised('approved', 'yes')]);
        $resumed = $harness->turn([ReplayHarness::resumed()]);
        $harness->turn([ReplayHarness::completed(2, 'shipped')]);

        $this->assertSame([], $suspended->actions);
        $this->assertSame([], $buffered->actions);
        // The completion and the event were both delivered while suspended, so the wait finds the event.
        $this->assertSame([2], array_keys($resumed->actions));
        $this->assertSame('Finish', $resumed->actions[2]->name);
        $this->assertSame(['yes', 'shipped'], $harness->observed());
        $harness->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testEventBufferedWhileSuspendedDoesNotTurnAnExistingTimeoutIntoAnEarlyWait(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $seen[] = yield $ctx->waitForExternalEvent('approved', 60);
            $seen[] = yield $ctx->callActivity('Finish');
        };
        $harness = new ReplayHarness($orchestrator);

        $started = $harness->turn();
        $harness->turn([ReplayHarness::suspended()]);
        $harness->turn([ReplayHarness::eventRaised('approved', 'yes')]);
        $resumed = $harness->turn([ReplayHarness::resumed()]);
        $harness->turn([ReplayHarness::completed(2, 'shipped')]);

        $this->assertSame([CreateEventTimeout::class], ReplayHarness::actionClasses($started->actions));
        $this->assertSame([2], array_keys($resumed->actions));
        $this->assertSame('Finish', $resumed->actions[2]->name);
        $this->assertSame(['yes', 'shipped'], $harness->observed());
        $harness->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    public function testEarlyEventIsClaimedByOnlyOneOfTwoConcurrentTimedWaits(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            yield $ctx->callActivity('Prepare');

            $a = $ctx->waitForExternalEvent('approved', 60);
            $b = $ctx->waitForExternalEvent('approved', 60);
            $winner = yield $ctx->whenAny([$a, $b]);

            $seen[] = [$winner === $a, $winner->getResult()];
        };
        $harness = new ReplayHarness($orchestrator);

        $harness->turn();
        $harness->turn([ReplayHarness::eventRaised('approved', 'yes')]);
        $reached = $harness->turn([ReplayHarness::completed(1)]);

        // One event, two waits: the first takes it without a timer, the second gets a timeout timer.
        $this->assertSame([CreateEventTimeout::class, CompleteOrchestration::class], ReplayHarness::actionClasses($reached->actions));
        $this->assertSame([2, 3], array_keys($reached->actions));
        $this->assertSame([[true, 'yes']], $harness->observed());
        $harness->assertReplayStable();
        $this->assertFullHistoryReplaysWithoutNewActions($orchestrator, $harness);
    }

    /**
     * Generation 0: Prepare, a timed wait, Finish, then continue as new. Generation 1: a timed wait, then Second.
     */
    private function twoGenerationsWithTimedWaits(): callable
    {
        return static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            if ($input['generation'] === 0) {
                yield $ctx->callActivity('Prepare');
                yield $ctx->waitForExternalEvent('approved', 60);
                yield $ctx->callActivity('Finish');
                $ctx->continueAsNew(['generation' => 1]);
            }

            $seen[] = yield $ctx->waitForExternalEvent('approved', 60);
            $seen[] = yield $ctx->callActivity('Second');
        };
    }

    /**
     * Prepare, then a timed wait for 'approved', then Finish.
     */
    private function prepareWaitFinish(): callable
    {
        return static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            yield $ctx->callActivity('Prepare');
            $seen[] = yield $ctx->waitForExternalEvent('approved', 60);
            $seen[] = yield $ctx->callActivity('Finish');
        };
    }

    /**
     * Replaying everything the sidecar recorded, later events included, must not allocate or emit anything new.
     */
    private function assertFullHistoryReplaysWithoutNewActions(
        callable $orchestrator,
        ReplayHarness $harness,
        mixed $input = null,
    ): void {
        $markerFree = array_values(array_filter(
            $harness->history(),
            static fn(array $event): bool => $event['type'] !== 'workflowStarted',
        ));

        // The sidecar puts a marker at the start of every delivery, but the allocation must not depend on it.
        foreach ([$harness->history(), $markerFree] as $history) {
            $result = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('replay-1')->execute(
                static fn(WorkflowContext $ctx, mixed $input): mixed => $orchestrator($ctx, $input, new ArrayObject()),
                $input,
                $history,
            );

            $this->assertInstanceOf(OrchestrationResult::class, $result);
            $this->assertSame(
                [],
                array_filter(
                    $result->actions,
                    static fn(OrchestrationAction $action): bool => !$action instanceof CompleteOrchestration
                        && !$action instanceof ContinueAsNew,
                ),
            );
        }
    }
}
