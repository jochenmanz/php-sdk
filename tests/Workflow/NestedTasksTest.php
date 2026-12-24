<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NestedTasksTest extends TestCase
{
    public function testEventRaisedBeforeTheCompositeWasCreatedResolvesIt(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $ctx->callActivity('Prepare')->await();

            $approval = $ctx->waitForExternalEvent('approved');
            $deadline = $ctx->createTimer(3600);
            $winner = $ctx->whenAny([$approval, $deadline])->await();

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
            $seen[] = $ctx->whenAll([
                'first' => $ctx->waitForExternalEvent('go'),
                'second' => $ctx->waitForExternalEvent('go'),
            ])->await();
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

    public function testNestedWhenAllInsideWhenAnyResolvesWhenTheInnerOneFinishesFirst(): void
    {
        $orchestrator = static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            $timer = $ctx->createTimer(60);
            $both = $ctx->whenAll([$a, $b]);

            $winner = $ctx->whenAny([$both, $timer])->await();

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

    public function testNestedWhenAnyInsideWhenAllYieldsTheInnerWinnerTask(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            $c = $ctx->callActivity('C');

            $results = $ctx->whenAll([$ctx->whenAny([$a, $b]), $c])->await();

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
                $a->await();
            } catch (TaskFailedException $e) {
                $seen[] = $e->errorType;
            }

            try {
                $ctx->whenAll([$a, $b])->await();
            } catch (TaskFailedException $e) {
                $seen[] = 'all:' . $e->errorType;
            }

            $winner = $ctx->whenAny([$a, $b])->await();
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

            $seen[] = $ctx->whenAll([$a])->await();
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

            $ctx->whenAny([$a, $b])->await();
            $times['any'] = $ctx->getCurrentDateTime()->format('H:i');
            $flags['any'] = $ctx->isReplaying();

            $ctx->whenAll([$a, $b])->await();
            $times['all'] = $ctx->getCurrentDateTime()->format('H:i');
            $flags['all'] = $ctx->isReplaying();

            // A is older than the clock now. Yielding a resolved task again is not a new resumption.
            $a->await();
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
            $ctx->createTimer(1)->await();
        }, null);
    }

    public function testCompositesAllocateNoSequenceIds(): void
    {
        $result = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('ids-1')->execute(static function (WorkflowContext $ctx) {
            $a = $ctx->callActivity('A');
            $ctx->whenAll([$a, $ctx->whenAny([$a])]);
            $ctx->whenAny([$ctx->whenAll([])]);
            $ctx->callActivity('B')->await();
        }, null);

        $this->assertSame([1, 2], array_keys($result->actions));
    }
}
