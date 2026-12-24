<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Tests\Mocks\ArrayHistoryExecutor;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\ExternalEventTimeoutException;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\CreateEventTimeout;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\WorkflowContext;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * An event may arrive before the workflow waits for it, or while it waits. A wait with a timeout starts a timer only in the
 * second case, and every replay has to decide the same, or all later sequence IDs shift.
 */
final class ExternalEventTest extends TestCase
{
    /** @return iterable<string, array{list<list<array<string, mixed>>>, list<list<int>>}> events and started IDs of each turn */
    public static function arrivals(): iterable
    {
        $event = ReplayHarness::eventRaised('approved', 'yes');
        $prepared = ReplayHarness::completed(1);
        $marker = static fn(string $time): array => ['type' => 'workflowStarted', 'timestamp' => new DateTimeImmutable("2026-01-01T{$time}Z")];

        yield 'early, in a turn of its own' => [[[], [$event], [$prepared]], [[1], [], [2]]];
        yield 'early, in the turn that gets to the wait' => [[[], [$prepared, $event]], [[1], [2]]];
        yield 'early, behind another start of the turn' => [
            [[], [$marker('00:01:10'), $prepared, $marker('00:01:20'), $event]],
            [[1], [2]],
        ];
        yield 'early, during a suspension' => [
            [[], [ReplayHarness::suspended(), $prepared], [$event], [ReplayHarness::resumed()]],
            [[1], [], [], [2]],
        ];
        yield 'while the workflow waits' => [[[], [$prepared], [$event]], [[1], [2], [3]]];
        yield 'while the workflow waits, in a turn with several starts' => [
            [[], [$prepared], [$marker('00:02:10'), $marker('00:02:20'), $event]],
            [[1], [2], [3]],
        ];
        yield 'while the workflow waits in a suspension' => [
            [[], [$prepared], [ReplayHarness::suspended()], [$event], [ReplayHarness::resumed()]],
            [[1], [2], [], [], [3]],
        ];
    }

    /**
     * @param list<list<array<string, mixed>>> $turns
     * @param list<list<int>> $started
     */
    #[DataProvider('arrivals')]
    public function testOnlyAWaitWithoutAnEventStartsATimer(array $turns, array $started): void
    {
        $workflow = static function (WorkflowContext $ctx): array {
            $ctx->callActivity('Prepare')->await();

            return [$ctx->waitForExternalEvent('approved', 60)->await(), $ctx->callActivity('Finish')->await()];
        };
        $h = new ReplayHarness($workflow);
        $answers = array_map(static fn(array $events): array => $h->turn($events)->actions, $turns);
        $finish = array_last($started)[0];
        $end = $h->turn([ReplayHarness::completed($finish, 'shipped')])->actions;

        self::assertSame($started, array_map(array_keys(...), $answers));
        self::assertSame('Finish', array_last($answers)[$finish]->name);
        if ($finish === 3) {
            self::assertEquals(new CreateEventTimeout(new DateTimeImmutable('2026-01-01T00:02:00Z'), 'approved'), $answers[1][2]);
        }
        self::assertEquals([$finish + 1 => new CompleteOrchestration(['yes', 'shipped'])], $end);
        $h->assertReplayStable();
        self::assertWholeHistoryStartsNothing($workflow, $h);
    }

    public function testATimerOfTheWorkflowIsNotTakenForTheTimeoutOfAnEarlierWait(): void
    {
        $workflow = static function (WorkflowContext $ctx): mixed {
            $ctx->callActivity('Prepare')->await();
            $event = $ctx->waitForExternalEvent('approved', 60)->await();
            $ctx->createTimer(10)->await();

            return $event;
        };
        $h = new ReplayHarness($workflow);
        $h->turn();
        $h->turn([ReplayHarness::eventRaised('approved', 'yes')]);
        self::assertEquals([2 => new CreateTimer(new DateTimeImmutable('2026-01-01T00:02:10Z'))], $h->turn([ReplayHarness::completed(1)])->actions);
        self::assertEquals([3 => new CompleteOrchestration('yes')], $h->turn([ReplayHarness::timerFired(2)])->actions);
        $h->assertReplayStable();
        self::assertWholeHistoryStartsNothing($workflow, $h);
    }

    public function testAnEventAfterTheTimeoutGoesToTheNextWait(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): array {
            try {
                return [$ctx->waitForExternalEvent('approved', 30)->await()];
            } catch (ExternalEventTimeoutException $timeout) {
                return [$timeout->eventName, $ctx->waitForExternalEvent('approved')->await()];
            }
        });
        $h->turn();

        $end = $h->turn([ReplayHarness::timerFired(1), ReplayHarness::eventRaised('approved', 'late')])->actions;

        self::assertEquals([2 => new CompleteOrchestration(['approved', 'late'])], $end);
        $h->assertReplayStable();
    }

    public function testATimeoutOfZeroEndsAtTheCurrentTime(): void
    {
        $h = new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->waitForExternalEvent('go', 0)->await());

        self::assertEquals([1 => new CreateEventTimeout(new DateTimeImmutable('2026-01-01T00:00:00Z'), 'go')], $h->turn()->actions);
    }

    public function testAnAnsweredWaitTakesNoSecondEvent(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): array {
            $wait = $ctx->waitForExternalEvent('go');

            return [$wait->await(), $wait->await(), $ctx->waitForExternalEvent('go')->await()];
        });
        $h->turn();
        self::assertSame([], $h->turn([ReplayHarness::eventRaised('go', 'one')])->actions);
        self::assertEquals([1 => new CompleteOrchestration(['one', 'one', 'two'])], $h->turn([ReplayHarness::eventRaised('go', 'two')])->actions);
        $h->assertReplayStable();
    }

    public function testAWaitThatLostARaceLeavesItsEventToTheNextWait(): void
    {
        $workflow = static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): void {
            $event = $ctx->waitForExternalEvent('go');
            $work = $ctx->callActivity('Work');
            $seen[] = $ctx->whenAny([$event, $work])->await() === $work ? 'work' : 'event';
            $seen[] = $ctx->waitForExternalEvent('go')->await();
        };
        $event = ReplayHarness::eventRaised('go', 'e');
        foreach ([
            [[ReplayHarness::completed(1), $event], ['work', 'e']],
            [[$event, ReplayHarness::completed(1)], ['event']],
        ] as [$events, $seen]) {
            $h = new ReplayHarness($workflow);
            $h->turn();
            $h->turn($events);
            self::assertSame($seen, $h->observed());
            $h->assertReplayStable();
        }
    }

    public function testParallelWaitsTakeTheEventsInTheirOrder(): void
    {
        $h = new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->whenAll([
            'first' => $ctx->waitForExternalEvent('go'),
            'second' => $ctx->waitForExternalEvent('go'),
        ])->await());
        $h->turn();
        self::assertSame([], $h->turn([ReplayHarness::eventRaised('go', 'e1')])->actions);
        self::assertEquals(
            [1 => new CompleteOrchestration(['first' => 'e1', 'second' => 'e2'])],
            $h->turn([ReplayHarness::eventRaised('go', 'e2')])->actions,
        );
        $h->assertReplayStable();
    }

    public function testWaitsKeepTheirOwnDeadlinesWhenAwaitedInAnotherOrder(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): string {
            $a = $ctx->waitForExternalEvent('go', 10);
            $b = $ctx->waitForExternalEvent('GO', 30);
            try {
                $ctx->whenAll([$ctx->whenAll([$b]), $a])->await();
            } catch (ExternalEventTimeoutException) {
                return 'expired';
            }

            return 'both';
        });
        $timers = $h->turn([ReplayHarness::eventRaised('go')])->actions;
        $ten = array_keys(array_filter($timers, static fn($timer): bool => $timer->fireAt->format('s') === '10'));
        self::assertCount(1, $ten);
        self::assertSame('expired', array_first($h->turn([ReplayHarness::timerFired($ten[0])])->actions)->result);
        $h->assertReplayStable();
    }

    #[TestWith([null])]
    #[TestWith([30])]
    public function testWaitsWithAnEventForEachNeedNoTimerInAnyOrder(?int $timeout): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) use ($timeout): void {
            $a = $ctx->waitForExternalEvent('go', 10);
            $b = $ctx->waitForExternalEvent('GO', $timeout);
            $ctx->whenAll([$b, $a])->await();
            $ctx->callActivity('Next')->await();
        });
        $actions = $h->turn([ReplayHarness::eventRaised('go'), ReplayHarness::eventRaised('go')])->actions;
        self::assertSame([1], array_keys($actions));
        self::assertSame('Next', $actions[1]->name);
        $h->assertReplayStable();
    }

    public function testAnOlderWaitThatIsAwaitedLaterLeavesNoTimerBehind(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): void {
            $first = $ctx->waitForExternalEvent('go');
            $ctx->callActivity('Prepare')->await();
            $second = $ctx->waitForExternalEvent('go', 10);
            $ctx->whenAll([$second, $first])->await();
            $ctx->callActivity('Next')->await();
        });
        $h->turn();
        $actions = $h->turn([ReplayHarness::eventRaised('go'), ReplayHarness::eventRaised('go'), ReplayHarness::completed(1)])->actions;
        self::assertSame([2], array_keys($actions));
        self::assertSame('Next', $actions[2]->name);
        $h->assertReplayStable();
    }

    public function testAWaitThatTimedOutReservesNoEvent(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): void {
            $first = $ctx->waitForExternalEvent('go', 5);
            $ctx->callActivity('Prepare')->await();
            $second = $ctx->waitForExternalEvent('go', 10);
            try {
                $first->await();
            } catch (ExternalEventTimeoutException) {
                $ctx->whenAll([$ctx->waitForExternalEvent('go'), $ctx->waitForExternalEvent('go'), $second])->await();
            }
        });
        $h->turn();
        $actions = $h->turn([
            ReplayHarness::timerFired(1),
            ReplayHarness::eventRaised('go'),
            ReplayHarness::eventRaised('go'),
            ReplayHarness::completed(2),
        ])->actions;
        self::assertSame([3], array_keys($actions));
        self::assertSame('00:01:10', $actions[3]->fireAt->format('H:i:s'));
        $h->turn([ReplayHarness::eventRaised('go')]);
        $h->assertReplayStable();
    }

    /**
     * Also without the starts of the turns: which event was early must follow from the recorded tasks alone.
     */
    private static function assertWholeHistoryStartsNothing(callable $workflow, ReplayHarness $h): void
    {
        $withoutStarts = array_filter($h->history(), static fn(array $event): bool => $event['type'] !== 'workflowStarted');
        foreach ([$h->history(), array_values($withoutStarts)] as $history) {
            $actions = new ArrayHistoryExecutor('replay-1')->execute($workflow, null, $history)->actions;
            self::assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($actions));
        }
    }
}
