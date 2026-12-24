<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use ArrayObject;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\ExternalEventTimeoutException;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\WorkflowContext;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/**
 * The harness is the replay-determinism check later workflow tickets rely on, so these tests
 * run it over the patterns the executor supports today and prove it fails on unstable code.
 */
class ReplayHarnessTest extends TestCase
{
    public function testSequentialActivitiesReplayStably(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A', $input)->await();
            $seen[] = [$a, $ctx->getCurrentDateTime()->format('H:i')];
            $b = $ctx->callActivity('B', $a)->await();
            $seen[] = [$b, $ctx->getCurrentDateTime()->format('H:i')];

            return [$a, $b];
        }, input: 'in');

        $first = $harness->turn();
        $second = $harness->turn([ReplayHarness::completed(1, 'x')]);
        $third = $harness->turn([ReplayHarness::completed(2, 'y')]);

        $this->assertEquals(new ScheduleTask('A', 'in', $first->actions[1]->taskExecutionId), $first->actions[1]);
        $this->assertEquals(new ScheduleTask('B', 'x', $second->actions[2]->taskExecutionId), $second->actions[2]);
        $this->assertInstanceOf(CompleteOrchestration::class, $third->actions[3]);
        $this->assertSame(['x', 'y'], $third->actions[3]->result);
        $this->assertSame([['x', '00:01'], ['y', '00:02']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testTimerReplaysStably(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $ctx->createTimer(30)->await();
            $seen[] = $ctx->getCurrentDateTime()->format('H:i:s');
            $ctx->callActivity('After')->await();
        });

        $first = $harness->turn();
        $harness->turn([ReplayHarness::timerFired(1)]);

        $this->assertEquals(new \DateTimeImmutable('2026-01-01T00:00:30.000+00:00'), $first->actions[1]->fireAt);
        $this->assertSame(['00:01:00'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testEventWithTimeoutReplaysStablyWhenTheEventWins(): void
    {
        $harness = $this->eventWithTimeout();

        $harness->turn();
        $harness->turn([ReplayHarness::eventRaised('approved', 'yes')], at: '2026-01-01T00:00:10+00:00');
        $harness->turn([ReplayHarness::completed(2)]);

        $this->assertSame([['event', 'yes']], $harness->observed(1));
        $harness->assertReplayStable();
    }

    public function testEventWithTimeoutReplaysStablyWhenTheTimeoutWins(): void
    {
        $harness = $this->eventWithTimeout();

        $harness->turn();
        $harness->turn([ReplayHarness::timerFired(1)], at: '2026-01-01T00:01:00+00:00');
        $harness->turn([ReplayHarness::completed(2)]);

        $this->assertSame([['timeout', 'approved']], $harness->observed(1));
        $harness->assertReplayStable();
    }

    public function testEventThatArrivedInAnEarlierTurnIsConsumedWithoutAMismatch(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $ctx->callActivity('A')->await();
            // The event is already in history when this wait starts, so no timeout timer is created.
            $seen[] = $ctx->waitForExternalEvent('approved', 60)->await();

            return 'done';
        });

        $harness->turn();
        $early = $harness->turn([ReplayHarness::eventRaised('approved', 'early')]);
        $resumed = $harness->turn([ReplayHarness::completed(1)]);

        $this->assertSame([], $early->actions);
        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($resumed->actions));
        $this->assertSame(['early'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testContinueAsNewGenerationReplaysItsOwnHistory(): void
    {
        $orchestrator = $this->twoGenerations();

        $first = new ReplayHarness($orchestrator, ['generation' => 0]);
        $first->turn();
        $continued = $first->turn([ReplayHarness::completed(1, 'carried')]);
        $this->assertSame([ContinueAsNew::class], ReplayHarness::actionClasses($continued->actions));
        $newInput = $continued->actions[0]->newInput;
        $first->assertReplayStable();

        // The new generation starts with an empty history. Its timer takes sequence ID 1, which
        // the first generation used for an activity, so it must replay from its own history alone.
        $second = new ReplayHarness($orchestrator, $newInput);
        $started = $second->turn();
        $second->turn([ReplayHarness::timerFired(1)]);
        $finished = $second->turn([ReplayHarness::completed(2, 'ok')]);

        $this->assertSame([CreateTimer::class], ReplayHarness::actionClasses($started->actions));
        $this->assertSame(['carried', 'ok'], $finished->actions[3]->result);
        $second->assertReplayStable();
    }

    public function testChildWorkflowReplaysStably(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $seen[] = $ctx->callChildWorkflow('Child', ['n' => 1])->await();

            return 'done';
        });

        $first = $harness->turn();
        $harness->turn([ReplayHarness::childCompleted(1, 'child-result')]);

        $this->assertInstanceOf(CreateChildWorkflow::class, $first->actions[1]);
        $this->assertSame(['child-result'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testSuspendAndResumeReplayStably(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $seen[] = $ctx->callActivity('A')->await();
            $ctx->callActivity('B')->await();
        });

        $harness->turn();
        $suspended = $harness->turn([ReplayHarness::suspended(), ReplayHarness::completed(1, 'x')]);
        $resumed = $harness->turn([ReplayHarness::resumed()]);

        $this->assertSame([], $suspended->actions);
        $this->assertSame('B', $resumed->actions[2]->name);
        $this->assertSame(['x'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testAWorkflowWhoseReplayStartsOtherKindsOfTasksIsRejected(): void
    {
        $run = 0;
        $harness = new ReplayHarness(static function (WorkflowContext $ctx) use (&$run) {
            // First execution calls an activity; every replay creates a timer at the same ID.
            ($run++ === 0 ? $ctx->callActivity('A') : $ctx->createTimer(5))->await();
        });
        $harness->turn();

        $this->expectException(NonDeterministicWorkflowException::class);

        $harness->assertReplayStable();
    }

    public function testAWorkflowThatSeesOtherResultsOnReplayIsRejected(): void
    {
        $run = 0;
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) use (
            &$run,
        ) {
            $seen[] = $run++;
            $ctx->callActivity('A')->await();
        });
        $harness->turn();

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('changed what the orchestrator observed');

        $harness->assertReplayStable();
    }

    public function testAWorkflowWhoseReplaySendsOtherInputsIsRejected(): void
    {
        $run = 0;
        $harness = new ReplayHarness(static function (WorkflowContext $ctx) use (&$run) {
            $ctx->callActivity('A', ['attempt' => $run++])->await();
        });
        $harness->turn();

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('did not reproduce');

        $harness->assertReplayStable();
    }

    /**
     * Generation 0 runs an activity and continues as new; generation 1 starts with a timer.
     */
    private function twoGenerations(): callable
    {
        return static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            if ($input['generation'] === 0) {
                $carried = $ctx->callActivity('FirstGenerationWork')->await();
                $ctx->continueAsNew(['generation' => 1, 'carried' => $carried]);
            }

            $ctx->createTimer(10)->await();
            $result = $ctx->callActivity('SecondGenerationWork', $input['carried'])->await();

            return [$input['carried'], $result];
        };
    }

    private function eventWithTimeout(): ReplayHarness
    {
        return new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            try {
                $seen[] = ['event', $ctx->waitForExternalEvent('approved', 60)->await()];
            } catch (ExternalEventTimeoutException $e) {
                $seen[] = ['timeout', $e->eventName];
            }

            $ctx->callActivity('Finish')->await();
        });
    }
}
