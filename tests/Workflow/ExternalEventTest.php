<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\CreateEventTimeout;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Replay\OrchestrationResult;
use Dapr\Workflow\WorkflowContext;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class EarlyEventTest extends TestCase
{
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

    public function testEventRaisedInTheTurnThatResumedTheWorkflowIsEarly(): void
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

    public function testEventRaisedWithTheStartOfTheWorkflowIsEarly(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $seen[] = $ctx->waitForExternalEvent('approved', 60)->await();
            $seen[] = $ctx->callActivity('Finish')->await();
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
            $seen[] = $ctx->waitForExternalEvent('go', 60)->await();
            $seen[] = $ctx->callActivity('Next')->await();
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
            $ctx->callActivity('Prepare')->await();
            $seen[] = $ctx->waitForExternalEvent('approved', 60)->await();
            $ctx->createTimer(10)->await();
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
            $seen[] = $ctx->waitForExternalEvent('approved', 60)->await();
            $seen[] = $ctx->callActivity('Finish')->await();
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
            $ctx->callActivity('Prepare')->await();

            $a = $ctx->waitForExternalEvent('approved', 60);
            $b = $ctx->waitForExternalEvent('approved', 60);
            $winner = $ctx->whenAny([$a, $b])->await();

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
                $ctx->callActivity('Prepare')->await();
                $ctx->waitForExternalEvent('approved', 60)->await();
                $ctx->callActivity('Finish')->await();
                $ctx->continueAsNew(['generation' => 1]);
            }

            $seen[] = $ctx->waitForExternalEvent('approved', 60)->await();
            $seen[] = $ctx->callActivity('Second')->await();
        };
    }

    /**
     * Prepare, then a timed wait for 'approved', then Finish.
     */
    private function prepareWaitFinish(): callable
    {
        return static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $ctx->callActivity('Prepare')->await();
            $seen[] = $ctx->waitForExternalEvent('approved', 60)->await();
            $seen[] = $ctx->callActivity('Finish')->await();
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
