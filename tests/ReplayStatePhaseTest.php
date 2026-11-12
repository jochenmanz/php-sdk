<?php

declare(strict_types=1);

use Dapr\Workflow\Runtime\HistoryEventArrays;
use Dapr\Workflow\Runtime\OrchestrationExecutor;
use Dapr\Workflow\Runtime\OrchestrationPhase;
use Dapr\Workflow\Runtime\ReplayState;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\TestCase;

/**
 * An orchestration is active, suspended or terminated, and never two of those at once.
 */
class ReplayStatePhaseTest extends TestCase
{
    public function testSuspendAndResumeMoveBetweenActiveAndSuspended(): void
    {
        $state = new ReplayState();
        self::assertSame(OrchestrationPhase::Active, $state->phase);

        $this->apply($state, ['type' => 'executionSuspended']);
        self::assertSame(OrchestrationPhase::Suspended, $state->phase);
        self::assertTrue($state->isSuspended);
        self::assertFalse($state->isTerminated);

        $this->apply($state, ['type' => 'executionResumed']);
        self::assertSame(OrchestrationPhase::Active, $state->phase);
        self::assertFalse($state->isSuspended);
    }

    public function testTerminateWhileSuspendedEndsTheOrchestrationAndDropsBufferedEvents(): void
    {
        $state = new ReplayState();
        $this->apply($state, ['type' => 'executionSuspended']);
        $this->apply($state, ['type' => 'eventRaised', 'eventName' => 'late', 'data' => 1]);

        $this->apply($state, ['type' => 'executionTerminated', 'output' => 'bye']);

        self::assertSame(OrchestrationPhase::Terminated, $state->phase);
        self::assertFalse($state->isSuspended, 'a terminated orchestration is not also suspended');
        self::assertTrue($state->isTerminated);
        self::assertSame('bye', $state->terminationOutput);
        self::assertSame([], $state->receivedEvents, 'the buffered event never applies');
    }

    public function testSuspendAfterTerminateKeepsTheOrchestrationTerminated(): void
    {
        $state = new ReplayState();
        $this->apply($state, ['type' => 'executionTerminated', 'output' => null]);

        $this->apply($state, ['type' => 'executionSuspended']);

        self::assertSame(OrchestrationPhase::Terminated, $state->phase);
    }

    public function testResumeWithoutSuspendIsIgnored(): void
    {
        $state = new ReplayState();

        $this->apply($state, ['type' => 'executionResumed']);

        self::assertSame(OrchestrationPhase::Active, $state->phase);
    }

    public function testSuspendThatArrivesWhileSuspendedIsBufferedAndSuspendsAgainAtResume(): void
    {
        $state = new ReplayState();
        $this->apply($state, ['type' => 'executionSuspended']);
        $this->apply($state, ['type' => 'executionSuspended']);
        $this->apply($state, ['type' => 'eventRaised', 'eventName' => 'e', 'data' => 1]);

        $this->apply($state, ['type' => 'executionResumed']);
        // Pinned: history that suspended twice needs two resumes. Replays decided it this way, so it must not change.
        self::assertSame(OrchestrationPhase::Suspended, $state->phase);
        self::assertArrayNotHasKey('e', $state->receivedEvents);

        $this->apply($state, ['type' => 'executionResumed']);
        self::assertSame(OrchestrationPhase::Active, $state->phase);
        self::assertCount(1, $state->receivedEvents['e']);
    }

    public function testEventsBufferedWhileSuspendedTakeTheirOrderAtResume(): void
    {
        $state = new ReplayState();
        $this->apply($state, ['type' => 'executionSuspended']);
        $this->apply($state, ['type' => 'eventRaised', 'eventName' => 'e', 'data' => 1]);
        $this->apply($state, ['type' => 'timerCreated', 'taskId' => 1]);
        $this->apply($state, ['type' => 'executionResumed']);

        // Arrival order would be 1 and 2. Changing that re-decides every race in a history that crossed a suspension.
        self::assertSame(2, $state->receivedEvents['e'][0]['at']->order);
        self::assertSame(3, $state->scheduled[1]['order']);
    }

    public function testSuspendedOrchestrationRunsToPublishItsStatusButEmitsNoActions(): void
    {
        $ran = 0;
        $orchestrator = static function (WorkflowContext $context) use (&$ran): string {
            ++$ran;
            $context->setCustomStatus('seen while suspended');

            return 'out';
        };

        $result = new OrchestrationExecutor('wf')->execute($orchestrator, null, [['type' => 'executionSuspended']]);

        self::assertSame(1, $ran);
        self::assertSame([], $result->actions);
        self::assertSame('seen while suspended', $result->customStatus);
    }

    /** @param array<string, mixed> $event */
    private function apply(ReplayState $state, array $event): void
    {
        $state->apply(HistoryEventArrays::read($event), replay: false);
    }
}
