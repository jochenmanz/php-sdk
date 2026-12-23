<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow\Internal\Replay;

use Dapr\Tests\Mocks\HistoryEventArrays;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\Internal\Replay\OrchestrationPhase;
use Dapr\Workflow\Internal\Replay\RecordedHistory;
use Dapr\Workflow\WorkflowContext;
use PHPUnit\Framework\TestCase;

/**
 * An orchestration is active, suspended or terminated, and never two of those at once.
 */
class RecordedHistoryTest extends TestCase
{
    public function testSuspendAndResumeMoveBetweenActiveAndSuspended(): void
    {
        $history = new RecordedHistory();
        self::assertSame(OrchestrationPhase::Active, $history->phase);

        $this->apply($history, ['type' => 'executionSuspended']);
        self::assertSame(OrchestrationPhase::Suspended, $history->phase);
        self::assertTrue($history->isSuspended);
        self::assertFalse($history->isTerminated);

        $this->apply($history, ['type' => 'executionResumed']);
        self::assertSame(OrchestrationPhase::Active, $history->phase);
        self::assertFalse($history->isSuspended);
    }

    public function testTerminateWhileSuspendedEndsTheOrchestrationAndDropsBufferedEvents(): void
    {
        $history = new RecordedHistory();
        $this->apply($history, ['type' => 'executionSuspended']);
        $this->apply($history, ['type' => 'eventRaised', 'eventName' => 'late', 'data' => 1]);

        $this->apply($history, ['type' => 'executionTerminated', 'output' => 'bye']);

        self::assertSame(OrchestrationPhase::Terminated, $history->phase);
        self::assertFalse($history->isSuspended, 'Terminated orchestration must not also be suspended');
        self::assertTrue($history->isTerminated);
        self::assertSame('bye', $history->terminationOutput);
        self::assertSame([], $history->raisedEvents, 'Buffered event must not apply');
    }

    public function testSuspendAfterTerminateKeepsTheOrchestrationTerminated(): void
    {
        $history = new RecordedHistory();
        $this->apply($history, ['type' => 'executionTerminated', 'output' => null]);

        $this->apply($history, ['type' => 'executionSuspended']);

        self::assertSame(OrchestrationPhase::Terminated, $history->phase);
    }

    public function testResumeWithoutSuspendIsIgnored(): void
    {
        $history = new RecordedHistory();

        $this->apply($history, ['type' => 'executionResumed']);

        self::assertSame(OrchestrationPhase::Active, $history->phase);
    }

    public function testSuspendThatArrivesWhileSuspendedIsBufferedAndSuspendsAgainAtResume(): void
    {
        $history = new RecordedHistory();
        $this->apply($history, ['type' => 'executionSuspended']);
        $this->apply($history, ['type' => 'executionSuspended']);
        $this->apply($history, ['type' => 'eventRaised', 'eventName' => 'e', 'data' => 1]);

        $this->apply($history, ['type' => 'executionResumed']);
        // Pinned behavior: double-suspend requires two resumes; replays depend on this ordering.
        self::assertSame(OrchestrationPhase::Suspended, $history->phase);
        self::assertArrayNotHasKey('e', $history->raisedEvents);

        $this->apply($history, ['type' => 'executionResumed']);
        self::assertSame(OrchestrationPhase::Active, $history->phase);
        self::assertCount(1, $history->raisedEvents['e']);
    }

    public function testEventsBufferedWhileSuspendedTakeTheirOrderAtResume(): void
    {
        $history = new RecordedHistory();
        $this->apply($history, ['type' => 'executionSuspended']);
        $this->apply($history, ['type' => 'eventRaised', 'eventName' => 'e', 'data' => 1]);
        $this->apply($history, ['type' => 'timerCreated', 'taskId' => 1]);
        $this->apply($history, ['type' => 'executionResumed']);

        // Arrival order would be 1 and 2. Changing that re-decides every race in a history that crossed a suspension.
        self::assertSame(2, $history->raisedEvents['e'][0]['at']->order);
        self::assertSame(3, $history->scheduled[1]['order']);
    }

    public function testSuspendedOrchestrationRunsToPublishItsStatusButEmitsNoActions(): void
    {
        $ran = 0;
        $orchestrator = static function (WorkflowContext $context) use (&$ran): string {
            ++$ran;
            $context->setCustomStatus('seen while suspended');

            return 'out';
        };

        $result = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('wf')->execute($orchestrator, null, [['type' => 'executionSuspended']]);

        self::assertSame(1, $ran);
        self::assertSame([], $result->actions);
        self::assertSame('seen while suspended', $result->customStatus);
    }

    /** @param array<string, mixed> $event */
    private function apply(RecordedHistory $history, array $event): void
    {
        $history->apply(HistoryEventArrays::read($event), replay: false);
    }
}
