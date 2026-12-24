<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class WhenAnyTest extends TestCase
{
    public function testWhenAnyReturnsTheWinningTaskForEachKindOfWinner(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $approval = $ctx->waitForExternalEvent('approved');
            $deadline = $ctx->createTimer(3600);
            $work = $ctx->callActivity('Work');

            $winner = $ctx->whenAny([$approval, $deadline, $work])->await();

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

            $winner = $ctx->whenAny([$a, $b])->await();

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

            $winner = $ctx->whenAny([$a, $b])->await();
            $seen[] = $winner === $a ? 'a-won' : 'b-won';
            $seen[] = $b->await();
            $seen[] = $c->await();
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

            $ctx->whenAny([$a, $b])->await();
            $seen[] = $b->await();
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

            $winner = $ctx->whenAny([$event, $work])->await();
            $seen[] = $winner === $work ? 'work' : 'event';
            $seen[] = $ctx->waitForExternalEvent('go')->await();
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

    public function testWhenAnyOverTwoWaitsForOneEventNameGivesTheEventToTheFirstWaitOnly(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->waitForExternalEvent('go');
            $b = $ctx->waitForExternalEvent('go');

            $winner = $ctx->whenAny([$a, $b])->await();
            $seen[] = [$winner === $a, $winner->getResult()];
            $seen[] = $b->await();
        });

        $harness->turn();
        $harness->turn([ReplayHarness::eventRaised('go', 'e1')]);
        $this->assertSame([[true, 'e1']], $harness->observed());

        $harness->turn([ReplayHarness::eventRaised('go', 'e2')]);
        $this->assertSame([[true, 'e1'], 'e2'], $harness->observed());
        $harness->assertReplayStable();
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

                $winner = $ctx->whenAny([$children[$order[0]], $children[$order[1]]])->await();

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
}
