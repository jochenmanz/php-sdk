<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Closure;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * whenAll() and whenAny(), alone and in each other.
 */
final class CompositeTaskTest extends TestCase
{
    public function testWhenAllKeepsTheKeysAndTheirOrderWhateverEndsFirst(): void
    {
        $h = new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->whenAll([
            'activity' => $ctx->callActivity('Work'),
            'child' => $ctx->callChildWorkflow('Sub'),
            'timer' => $ctx->createTimer(10),
            'event' => $ctx->waitForExternalEvent('go', 60),
        ])->await());

        self::assertSame([1, 2, 3, 4], array_keys($h->turn()->actions));
        self::assertSame([], $h->turn([ReplayHarness::eventRaised('go', 'e'), ReplayHarness::childCompleted(2, 'c')])->actions);
        $end = $h->turn([ReplayHarness::timerFired(3), ReplayHarness::completed(1, 'a')])->actions;
        self::assertSame(['activity' => 'a', 'child' => 'c', 'timer' => null, 'event' => 'e'], $end[5]->result);
        $h->assertReplayStable();
    }

    public function testWhenAllOfNothingIsDoneAtOnce(): void
    {
        $h = new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->whenAll([])->await());

        self::assertEquals([1 => new CompleteOrchestration([])], $h->turn()->actions);
    }

    public function testWhenAllFailsWithTheFirstFailureAndDoesNotWaitForTheOthers(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): void {
            try {
                $ctx->whenAll([$ctx->callActivity('Slow'), $ctx->callActivity('A'), $ctx->callActivity('B')])->await();
            } catch (TaskFailedException $failure) {
                $seen[] = $failure->taskName;
            }
            $seen[] = $ctx->callActivity('Recover')->await();
        });
        $h->turn();

        $failed = $h->turn([ReplayHarness::failed(3), ReplayHarness::failed(2)])->actions;
        self::assertSame('Recover', $failed[4]->name);
        self::assertSame(['B'], $h->observed(), 'first in the history, not in the list');
        self::assertSame([], $h->turn([ReplayHarness::completed(1, 'late')])->actions);
        $h->turn([ReplayHarness::completed(4, 'recovered')]);
        self::assertSame(['B', 'recovered'], $h->observed());
        $h->assertReplayStable();
    }

    public function testWhenAnyReturnsTheTaskThatEndedFirst(): void
    {
        $workflow = static function (WorkflowContext $ctx): array {
            $approval = $ctx->waitForExternalEvent('approved');
            $deadline = $ctx->createTimer(3600);
            $work = $ctx->callActivity('Work');
            $winner = $ctx->whenAny([$approval, $deadline, $work])->await();

            return [match ($winner) {
                $approval => 'event',
                $deadline => 'timer',
                $work => 'activity',
            }, $winner->getResult()];
        };
        foreach ([
            [ReplayHarness::eventRaised('approved', 'yes'), ['event', 'yes']],
            [ReplayHarness::timerFired(1), ['timer', null]],
            [ReplayHarness::completed(2, 'done'), ['activity', 'done']],
        ] as [$event, $winner]) {
            $h = new ReplayHarness($workflow);
            $h->turn();
            self::assertEquals([3 => new CompleteOrchestration($winner)], $h->turn([$event])->actions);
            $h->assertReplayStable();
        }
    }

    public function testWhenAnyDoesNotThrowTheFailureOfTheWinnerAndTheLoserCanBeAwaitedLater(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): void {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            $winner = $ctx->whenAny([$a, $b])->await();
            $seen[] = [$winner === $a, $winner->isFailed()];
            try {
                $winner->getResult();
            } catch (TaskFailedException $failure) {
                $seen[] = $failure->taskName;
            }
            $seen[] = $b->await();
        });
        $h->turn();
        $h->turn([ReplayHarness::failed(1)]);
        self::assertSame([[true, true], 'A'], $h->observed());
        $h->turn([ReplayHarness::completed(2, 'b')]);
        self::assertSame([[true, true], 'A', 'b'], $h->observed());
        $h->assertReplayStable();
    }

    /**
     * One event can end both tasks. Another choice would send running workflows down another path.
     */
    public function testWhenAnyDecidesATieByTheOrderOfItsTasks(): void
    {
        foreach (['task', 'group'] as $first) {
            $h = new ReplayHarness(static function (WorkflowContext $ctx) use ($first): string {
                $task = $ctx->callActivity('A');
                $group = $ctx->whenAll([$task]);
                $winner = $ctx->whenAny($first === 'task' ? [$task, $group] : [$group, $task])->await();

                return $winner === $task ? 'task' : 'group';
            });
            $h->turn();
            self::assertSame($first, $h->turn([ReplayHarness::completed(1)])->actions[2]->result);
            $h->assertReplayStable();
        }
    }

    public function testWhenAllInWhenAnyWinsOnlyWhenItIsComplete(): void
    {
        $workflow = static function (WorkflowContext $ctx): mixed {
            $both = $ctx->whenAll([$ctx->callActivity('A'), $ctx->callActivity('B')]);
            $winner = $ctx->whenAny([$both, $ctx->createTimer(60)])->await();

            return $winner === $both ? $winner->getResult() : 'timer';
        };
        foreach ([[ReplayHarness::completed(2, 'b'), ['a', 'b']], [ReplayHarness::timerFired(3), 'timer']] as [$event, $result]) {
            $h = new ReplayHarness($workflow);
            $h->turn();
            self::assertSame([], $h->turn([ReplayHarness::completed(1, 'a')])->actions);
            self::assertEquals([4 => new CompleteOrchestration($result)], $h->turn([$event])->actions);
            $h->assertReplayStable();
        }
    }

    public function testWhenAnyInWhenAllGivesTheWinner(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): array {
            $b = $ctx->callActivity('B');
            [$winner, $c] = $ctx->whenAll([$ctx->whenAny([$ctx->callActivity('A'), $b]), $ctx->callActivity('C')])->await();

            return [$winner === $b, $winner->getResult(), $c];
        });
        $h->turn();
        $h->turn([ReplayHarness::completed(3, 'c')]);

        self::assertEquals([4 => new CompleteOrchestration([true, 'b', 'c'])], $h->turn([ReplayHarness::completed(1, 'b')])->actions);
        $h->assertReplayStable();
    }

    public function testTasksThatEndedBeforeTheGroupWasMadeCountInTheOrderOfTheHistory(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): void {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            foreach ([$a, $ctx->whenAll([$a, $b])] as $task) {
                try {
                    $task->await();
                } catch (TaskFailedException $failure) {
                    $seen[] = $failure->taskName;
                }
            }
            $seen[] = $ctx->whenAny([$a, $b])->await() === $b;
        });
        $h->turn();
        $h->turn([ReplayHarness::failed(2), ReplayHarness::failed(1)]);

        self::assertSame(['A', 'B', true], $h->observed());
        $h->assertReplayStable();
    }

    /** @return iterable<string, array{Closure(WorkflowContext): mixed, string}> */
    public static function unusableTasks(): iterable
    {
        yield 'nothing can win' => [static fn(WorkflowContext $ctx) => $ctx->whenAny([]), 'whenAny'];
        yield 'no task' => [static fn(WorkflowContext $ctx) => $ctx->whenAll(['x']), 'Task'];
        yield 'one task twice' => [static function (WorkflowContext $ctx): void {
            $task = $ctx->callActivity('A');
            $ctx->whenAny(['a' => $task, 'b' => $task]);
        }, 'twice'];
    }

    /**
     * @param Closure(WorkflowContext): mixed $group
     */
    #[DataProvider('unusableTasks')]
    public function testUnusableTasksAreRefusedAtTheCall(Closure $group, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new ReplayHarness($group)->turn();
    }
}
