<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow\Internal\Replay;

use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\WorkflowContext;
use DateTimeImmutable;
use Generator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * One executor can run many executions. Each starts from a clean slate: status, actions, and partial state from an
 * earlier execution must not leak into the next.
 */
class OrchestrationExecutorReuseTest extends TestCase
{
    public function testCustomStatusOfAnEarlierExecutionDoesNotLeakIntoTheNext(): void
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('wf-1');
        $withStatus = $executor->execute(static function (WorkflowContext $ctx): string {
            $ctx->setCustomStatus('processing');

            return 'done';
        }, null);

        $without = $executor->execute(static fn(): string => 'done', null);

        $this->assertSame('processing', $withStatus->customStatus);
        $this->assertNull($without->customStatus);
        $this->assertNull($executor->replay->customStatus);
    }

    public function testExecutionThatFailedLeavesNoStatusOrActionsBehind(): void
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('wf-1');
        try {
            $executor->execute(static function (WorkflowContext $ctx): Generator {
                $ctx->setCustomStatus('about to fail');
                $ctx->callActivity('Charge');
                $ctx->callActivity('Ship');
                throw new RuntimeException('application failure');
                yield;
            }, null);
            $this->fail('The orchestrator must fail.');
        } catch (RuntimeException) {
        }

        $next = $executor->execute(static function (WorkflowContext $ctx): Generator {
            yield $ctx->callActivity('Ship');
        }, null);

        $this->assertNull($next->customStatus);
        $this->assertEquals([1 => new ScheduleTask('Ship', null, $executor->replay->ids->taskExecutionId(1))], $next->actions);
    }

    public function testRepeatedExecutionOfTheSameHistoryGivesTheSameResult(): void
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('wf-1', 'exec-1');
        $orchestrator = static function (WorkflowContext $ctx): Generator {
            $ctx->setCustomStatus(['step' => 1]);
            $first = yield $ctx->callActivity('A');
            $timer = $ctx->createTimer(30);
            yield $timer;

            return [$first, $ctx->getRandomId('x'), $ctx->getCurrentDateTime()->format('c')];
        };
        $start = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $past = [
            ['type' => 'workflowStarted', 'timestamp' => $start],
            ['type' => 'executionStarted', 'name' => 'Wf', 'scheduledTime' => $start],
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'A'],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'a'],
        ];

        $first = $executor->execute($orchestrator, null, $past, []);
        $second = $executor->execute($orchestrator, null, $past, []);

        $this->assertEquals($first, $second);
        $this->assertSame(['step' => 1], $second->customStatus);
        $this->assertInstanceOf(ScheduleTask::class, $executor->execute($orchestrator, null)->actions[1]);
    }

    public function testSuspensionAndTerminationOfAnEarlierExecutionDoNotLeakIntoTheNext(): void
    {
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('wf-1');
        $orchestrator = static fn(): string => 'done';

        $executor->execute($orchestrator, null, [], [['type' => 'executionSuspended']]);
        $afterSuspension = $executor->execute($orchestrator, null);
        $executor->execute($orchestrator, null, [], [['type' => 'executionTerminated', 'output' => 'stop']]);
        $afterTermination = $executor->execute($orchestrator, null);

        $this->assertEquals([1 => new CompleteOrchestration('done')], $afterSuspension->actions);
        $this->assertEquals([1 => new CompleteOrchestration('done')], $afterTermination->actions);
    }
}
