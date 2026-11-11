<?php

declare(strict_types=1);

use Dapr\Mocks\ReplayHarness;
use Dapr\Workflow\Runtime\ContinueAsNewException;
use Dapr\Workflow\Runtime\ExternalEventTimeoutException;
use Dapr\Workflow\Runtime\NonDeterministicWorkflowException;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Dapr\Workflow\Runtime\Action\CompleteOrchestration;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflow;
use Dapr\Workflow\Runtime\Action\CreateTimer;
use Dapr\Workflow\Runtime\Action\ScheduleTask;

require_once __DIR__ . '/Mocks/ReplayHarness.php';

/**
 * The harness is the replay-determinism check later workflow tickets rely on, so these tests
 * run it over the patterns the executor supports today and prove it fails on unstable code.
 */
class ReplayHarnessTest extends TestCase
{
    public function testSequentialActivitiesReplayStably(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = yield $ctx->callActivity('A', $input);
            $seen[] = [$a, $ctx->getCurrentDateTime()->format('H:i')];
            $b = yield $ctx->callActivity('B', $a);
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
            yield $ctx->createTimer(30);
            $seen[] = $ctx->getCurrentDateTime()->format('H:i:s');
            yield $ctx->callActivity('After');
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
            yield $ctx->callActivity('A');
            // The event is already in history when this wait starts, so no timeout timer is created.
            $seen[] = yield $ctx->waitForExternalEvent('approved', 60);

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
        try {
            $first->turn([ReplayHarness::completed(1, 'carried')]);
            $this->fail('Expected the first generation to continue as new.');
        } catch (ContinueAsNewException $e) {
            $newInput = $e->newInput;
        }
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
            $seen[] = yield $ctx->callChildWorkflow('Child', ['n' => 1]);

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
            $seen[] = yield $ctx->callActivity('A');
            yield $ctx->callActivity('B');
        });

        $harness->turn();
        $suspended = $harness->turn([ReplayHarness::suspended(), ReplayHarness::completed(1, 'x')]);
        $resumed = $harness->turn([ReplayHarness::resumed()]);

        $this->assertSame([], $suspended->actions);
        $this->assertSame('B', $resumed->actions[2]->name);
        $this->assertSame(['x'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testHarnessRejectsOrchestratorWhoseReplayAllocatesDifferentKinds(): void
    {
        $run = 0;
        $harness = new ReplayHarness(static function (WorkflowContext $ctx) use (&$run) {
            // First execution calls an activity; every replay creates a timer at the same ID.
            yield $run++ === 0 ? $ctx->callActivity('A') : $ctx->createTimer(5);
        });
        $harness->turn();

        $this->expectException(NonDeterministicWorkflowException::class);

        $harness->assertReplayStable();
    }

    public function testHarnessRejectsOrchestratorWhoseObservationsChangeOnReplay(): void
    {
        $run = 0;
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) use (
            &$run,
        ) {
            $seen[] = $run++;
            yield $ctx->callActivity('A');
        });
        $harness->turn();

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('changed what the orchestrator observed');

        $harness->assertReplayStable();
    }

    public function testHarnessRejectsOrchestratorWhoseReplayEmitsDifferentPayloads(): void
    {
        $run = 0;
        $harness = new ReplayHarness(static function (WorkflowContext $ctx) use (&$run) {
            yield $ctx->callActivity('A', ['attempt' => $run++]);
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
                $carried = yield $ctx->callActivity('FirstGenerationWork');
                $ctx->continueAsNew(['generation' => 1, 'carried' => $carried]);
            }

            yield $ctx->createTimer(10);
            $result = yield $ctx->callActivity('SecondGenerationWork', $input['carried']);

            return [$input['carried'], $result];
        };
    }

    private function eventWithTimeout(): ReplayHarness
    {
        return new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            try {
                $seen[] = ['event', yield $ctx->waitForExternalEvent('approved', 60)];
            } catch (ExternalEventTimeoutException $e) {
                $seen[] = ['timeout', $e->eventName];
            }

            yield $ctx->callActivity('Finish');
        });
    }
}
