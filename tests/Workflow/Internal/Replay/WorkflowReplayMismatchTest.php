<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow\Internal\Replay;

use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\WorkflowContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Replay mismatch detection: when the orchestrator code allocates a sequence ID that history
 * already holds, the kind (and the activity or child-workflow name) must match.
 */
class WorkflowReplayMismatchTest extends TestCase
{
    public function testTimerRecordedWhereCodeNowCallsAnActivity(): void
    {
        $history = [
            ['type' => 'timerCreated', 'taskId' => 1],
            ['type' => 'timerFired', 'taskId' => 1],
        ];

        $this->expectException(NonDeterministicWorkflowException::class);
        $this->expectExceptionMessage(
            "sequence ID 1 was recorded in history as timer, but the orchestrator code now produces activity 'Charge'",
        );

        $this->replay(static function (WorkflowContext $ctx) {
            yield $ctx->callActivity('Charge');
        }, $history);
    }

    public function testActivityNameChange(): void
    {
        $history = [['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Charge']];

        $this->expectException(NonDeterministicWorkflowException::class);
        $this->expectExceptionMessage("activity 'Charge', but the orchestrator code now produces activity 'Refund'");

        $this->replay(static function (WorkflowContext $ctx) {
            yield $ctx->callActivity('Refund');
        }, $history);
    }

    public function testChildWorkflowReplacedByAnActivity(): void
    {
        $history = [['type' => 'childWorkflowInstanceCreated', 'taskId' => 1, 'name' => 'Fulfil']];

        $this->expectException(NonDeterministicWorkflowException::class);
        $this->expectExceptionMessage("child workflow 'Fulfil'");

        $this->replay(static function (WorkflowContext $ctx) {
            yield $ctx->callActivity('Fulfil');
        }, $history);
    }

    public function testExceptionExposesTheRecordedAndProducedKinds(): void
    {
        $history = [
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'A'],
            ['type' => 'childWorkflowInstanceCreated', 'taskId' => 2, 'name' => 'Fulfil'],
        ];

        try {
            $this->replay(static function (WorkflowContext $ctx) {
                $ctx->callActivity('A');
                $ctx->createTimer(5);
                yield $ctx->callActivity('B');
            }, $history);
            $this->fail('Expected a NonDeterministicWorkflowException.');
        } catch (NonDeterministicWorkflowException $e) {
            $this->assertSame(2, $e->sequenceId);
            $this->assertSame('childWorkflow', $e->recordedKind);
            $this->assertSame('Fulfil', $e->recordedName);
            $this->assertSame('timer', $e->producedKind);
            $this->assertNull($e->producedName);
        }
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    #[DataProvider('mismatchingCalls')]
    public function testEveryKindMismatchIsDetected(callable $call, array $history): void
    {
        $this->expectException(NonDeterministicWorkflowException::class);

        $this->replay(static function (WorkflowContext $ctx) use ($call) {
            yield $call($ctx);
        }, $history);
    }

    /**
     * @return iterable<string, array{callable, list<array<string, mixed>>}>
     */
    public static function mismatchingCalls(): iterable
    {
        $activity = ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Work'];
        $child = ['type' => 'childWorkflowInstanceCreated', 'taskId' => 1, 'name' => 'Work'];
        $timer = ['type' => 'timerCreated', 'taskId' => 1];

        yield 'activity recorded, code starts a child workflow' => [
            static fn(WorkflowContext $ctx) => $ctx->callChildWorkflow('Work'),
            [$activity],
        ];
        yield 'activity recorded, code creates a timer' => [
            static fn(WorkflowContext $ctx) => $ctx->createTimer(5),
            [$activity],
        ];
        yield 'activity recorded, code waits for an event with a timeout' => [
            static fn(WorkflowContext $ctx) => $ctx->waitForExternalEvent('go', 5),
            [$activity],
        ];
        yield 'child workflow recorded, code creates a timer' => [
            static fn(WorkflowContext $ctx) => $ctx->createTimer(5),
            [$child],
        ];
        yield 'child workflow name changed' => [
            static fn(WorkflowContext $ctx) => $ctx->callChildWorkflow('Other'),
            [$child],
        ];
        yield 'timer recorded, code starts a child workflow' => [
            static fn(WorkflowContext $ctx) => $ctx->callChildWorkflow('Work'),
            [$timer],
        ];
        yield 'event-timeout timer recorded, code calls an activity' => [
            static fn(WorkflowContext $ctx) => $ctx->callActivity('Work'),
            [$timer],
        ];
    }

    public function testMatchingReplayIsAccepted(): void
    {
        $history = [
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'A'],
            ['type' => 'taskCompleted', 'taskId' => 1, 'result' => 'a'],
            ['type' => 'childWorkflowInstanceCreated', 'taskId' => 2, 'name' => 'Child'],
            ['type' => 'timerCreated', 'taskId' => 3],
        ];

        $result = $this->replay(static function (WorkflowContext $ctx) {
            yield $ctx->callActivity('A');
            $child = $ctx->callChildWorkflow('Child');
            $timer = $ctx->createTimer(5);
            yield $child;
            yield $timer;
        }, $history);

        $this->assertSame([], $result->actions);
    }

    public function testLegacyTimersWithoutOriginsStillMatchUserTimersAndEventTimeouts(): void
    {
        // Older histories lack the timer origin.
        $history = [['type' => 'timerCreated', 'taskId' => 1]];

        $asUserTimer = $this->replay(static function (WorkflowContext $ctx) {
            yield $ctx->createTimer(5);
        }, $history);
        $asEventTimeout = $this->replay(static function (WorkflowContext $ctx) {
            yield $ctx->waitForExternalEvent('go', 5);
        }, $history);

        $this->assertSame([], $asUserTimer->actions);
        $this->assertSame([], $asEventTimeout->actions);
    }

    public function testHistoryWithoutNamesMatchesOnKindOnly(): void
    {
        $history = [
            ['type' => 'taskScheduled', 'taskId' => 1],
            ['type' => 'childWorkflowInstanceCreated', 'taskId' => 2],
        ];

        $result = $this->replay(static function (WorkflowContext $ctx) {
            $activity = $ctx->callActivity('Anything');
            $child = $ctx->callChildWorkflow('AnythingElse');
            yield $activity;
            yield $child;
        }, $history);

        $this->assertSame([], $result->actions);
    }

    public function testHistoryEventThatIsNeverAllocatedIsNotChecked(): void
    {
        $history = [
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'A'],
            ['type' => 'timerCreated', 'taskId' => 7],
        ];

        $result = $this->replay(static function (WorkflowContext $ctx) {
            yield $ctx->callActivity('A');
        }, $history);

        $this->assertSame([], $result->actions);
    }

    public function testExceptionIsNotCaughtByRuntimeExceptionHandlersInTheOrchestrator(): void
    {
        $history = [['type' => 'timerCreated', 'taskId' => 1]];
        $caught = false;

        try {
            $this->replay(static function (WorkflowContext $ctx) use (&$caught) {
                try {
                    yield $ctx->callActivity('A');
                } catch (\RuntimeException) {
                    $caught = true;
                }
            }, $history);
            $this->fail('Expected a NonDeterministicWorkflowException.');
        } catch (NonDeterministicWorkflowException) {
            $this->assertFalse($caught);
        }
    }

    public function testReusedExecutorForgetsTheRecordedHistoryOfAContinuedAsNewGeneration(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, array $input) {
            if ($input['generation'] === 0) {
                $ctx->callActivity('FirstGenerationWork');
                $ctx->continueAsNew(['generation' => 1]);
            }

            yield $ctx->createTimer(10);
        };
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('continued-1');

        $first = $executor->execute($orchestrator, ['generation' => 0], [
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'FirstGenerationWork'],
        ]);
        // The next generation's history starts empty and reuses sequence ID 1 for a timer.
        $this->assertSame([\Dapr\Workflow\Internal\Action\ContinueAsNew::class], ReplayHarness::actionClasses($first->actions));

        $result = $executor->execute($orchestrator, ['generation' => 1]);

        $this->assertSame([CreateTimer::class], ReplayHarness::actionClasses($result->actions));
        $this->assertSame([1], array_keys($result->actions));
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    private function replay(callable $orchestrator, array $history): \Dapr\Workflow\Internal\Replay\OrchestrationResult
    {
        return new \Dapr\Tests\Mocks\ArrayHistoryExecutor('mismatch-1')->execute($orchestrator, null, $history, []);
    }

    public function testTheFirstMismatchIsReportedAlsoWhenTheWorkflowGoesOn(): void
    {
        $this->expectException(NonDeterministicWorkflowException::class);
        $this->expectExceptionMessage('First');
        $this->replay(static function (WorkflowContext $ctx) {
            foreach (['First', 'Second'] as $name) {
                try {
                    $ctx->callActivity($name);
                } catch (\Throwable) {
                }
            }
            yield $ctx->callActivity('Third');
        }, [
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'A'],
            ['type' => 'taskScheduled', 'taskId' => 2, 'name' => 'B'],
        ]);
    }
}
