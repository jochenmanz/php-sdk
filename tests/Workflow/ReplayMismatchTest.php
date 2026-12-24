<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Closure;
use Dapr\Tests\Mocks\ArrayHistoryExecutor;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\WorkflowContext;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A workflow whose code no longer matches its history fails, instead of taking the result of another task.
 */
final class ReplayMismatchTest extends TestCase
{
    private const array ACTIVITY = ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Work'];

    private const array CHILD = ['type' => 'childWorkflowInstanceCreated', 'taskId' => 1, 'name' => 'Work'];

    private const array TIMER = ['type' => 'timerCreated', 'taskId' => 1];

    /** @return iterable<string, array{list<array<string, mixed>>, Closure(WorkflowContext): mixed, list<mixed>}> */
    public static function changedCode(): iterable
    {
        $retrying = static fn(WorkflowContext $ctx) => $ctx->callActivity('Work', retryPolicy: new RetryPolicy(3, 1));
        $activity = static fn(WorkflowContext $ctx) => $ctx->callActivity('Work');

        yield 'other activity' => [
            [self::ACTIVITY],
            static fn(WorkflowContext $ctx) => $ctx->callActivity('Other'),
            [1, 'activity', 'Work', 'activity', 'Other'],
        ];
        yield 'other child workflow' => [
            [self::CHILD],
            static fn(WorkflowContext $ctx) => $ctx->callChildWorkflow('Other'),
            [1, 'childWorkflow', 'Work', 'childWorkflow', 'Other'],
        ];
        yield 'activity instead of a child workflow' => [[self::CHILD], $activity, [1, 'childWorkflow', 'Work', 'activity', 'Work']];
        yield 'activity instead of a timer' => [[self::TIMER], $activity, [1, 'timer', null, 'activity', 'Work']];
        yield 'activity instead of an independent workflow' => [
            [['type' => 'detachedWorkflowInstanceCreated', 'taskId' => 1, 'instanceId' => 'x']],
            $activity,
            [1, 'independentWorkflow', null, 'activity', 'Work'],
        ];
        yield 'timer instead of a child workflow' => [
            [self::CHILD],
            static fn(WorkflowContext $ctx) => $ctx->createTimer(5),
            [1, 'childWorkflow', 'Work', 'timer', null],
        ];
        yield 'event timeout instead of an activity' => [
            [self::ACTIVITY],
            static fn(WorkflowContext $ctx) => $ctx->waitForExternalEvent('go', 5),
            [1, 'activity', 'Work', 'timer', null],
        ];
        yield 'retry timer instead of an activity' => [
            [self::ACTIVITY, ReplayHarness::failed(1), ['taskId' => 2] + self::ACTIVITY],
            $retrying,
            [2, 'activity', 'Work', 'timer', null],
        ];
        yield 'next attempt instead of a timer' => [
            [
                self::ACTIVITY,
                ReplayHarness::failed(1),
                ['taskId' => 2] + self::TIMER,
                ReplayHarness::timerFired(2),
                ['taskId' => 3] + self::TIMER,
            ],
            $retrying,
            [3, 'timer', null, 'activity', 'Work'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $history
     * @param Closure(WorkflowContext): mixed $call
     * @param list<mixed> $mismatch sequence ID, recorded kind and name, produced kind and name
     */
    #[DataProvider('changedCode')]
    public function testTheMismatchIsReportedEvenIfTheWorkflowCatchesIt(array $history, Closure $call, array $mismatch): void
    {
        $failure = self::mismatch(static function (WorkflowContext $ctx) use ($call): string {
            try {
                $call($ctx)->await();
            } catch (Throwable) {
            }

            return 'wrong result';
        }, $history);

        self::assertSame($mismatch, [
            $failure->sequenceId,
            $failure->recordedKind,
            $failure->recordedName,
            $failure->producedKind,
            $failure->producedName,
        ]);
    }

    public function testTheFirstMismatchComesBeforeAllThatFollowsFromIt(): void
    {
        $failure = self::mismatch(static function (WorkflowContext $ctx): void {
            try {
                $ctx->callActivity('First');
            } catch (Throwable) {
            }
            try {
                $ctx->callActivity('Second');
            } catch (Throwable $second) {
                throw new DomainException('The order failed', previous: $second);
            }
        }, [self::ACTIVITY, ['taskId' => 2] + self::ACTIVITY]);

        self::assertSame('First', $failure->producedName);
    }

    public function testAnActivityThatTheCodeNoLongerCallsIsAMismatch(): void
    {
        $this->expectException(NonDeterministicWorkflowException::class);
        new ArrayHistoryExecutor('w')->execute(static fn(): string => 'done', null, [self::ACTIVITY], [ReplayHarness::completed(1)]);
    }

    /**
     * Older histories have neither the names of the tasks nor the purpose of the timers.
     */
    public function testAHistoryWithoutNamesMatchesByKind(): void
    {
        $turn = new ArrayHistoryExecutor('w')->execute(static fn(WorkflowContext $ctx) => $ctx->whenAll([
            $ctx->callActivity('Work'),
            $ctx->callChildWorkflow('Work'),
            $ctx->createTimer(5),
            $ctx->waitForExternalEvent('go', 5),
        ])->await(), null, [
            ['type' => 'taskScheduled', 'taskId' => 1],
            ['type' => 'childWorkflowInstanceCreated', 'taskId' => 2],
            ['type' => 'timerCreated', 'taskId' => 3],
            ['type' => 'timerCreated', 'taskId' => 4],
        ]);

        self::assertSame([], $turn->actions);
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    private static function mismatch(Closure $workflow, array $history): NonDeterministicWorkflowException
    {
        try {
            new ArrayHistoryExecutor('w')->execute($workflow, null, $history);
        } catch (NonDeterministicWorkflowException $failure) {
            return $failure;
        }
        self::fail('The mismatch was swallowed.');
    }
}
