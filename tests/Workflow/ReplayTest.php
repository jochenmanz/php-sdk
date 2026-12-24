<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Closure;
use Dapr\Tests\Mocks\ArrayHistoryExecutor;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Action\TerminateOrchestration;
use Dapr\Workflow\WorkflowContext;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A workflow function and a history go in; the actions for Dapr come out.
 */
final class ReplayTest extends TestCase
{
    public function testEveryTurnStartsOnlyTheNextStep(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen): array {
            $a = $ctx->callActivity('A', $input)->await();
            $seen[] = [$a, $ctx->getCurrentDateTime()->format('H:i')];
            $b = $ctx->callActivity('B', $a)->await();
            $seen[] = [$b, $ctx->getCurrentDateTime()->format('H:i')];

            return [$a, $b];
        }, input: 'in');

        $first = $h->turn()->actions;
        $second = $h->turn([ReplayHarness::completed(1, 'x')])->actions;
        $third = $h->turn([ReplayHarness::completed(2, 'y')])->actions;

        self::assertEquals([1 => new ScheduleTask('A', 'in', $first[1]->taskExecutionId)], $first);
        self::assertEquals([2 => new ScheduleTask('B', 'x', $second[2]->taskExecutionId)], $second);
        self::assertEquals([3 => new CompleteOrchestration(['x', 'y'])], $third);
        self::assertSame([['x', '00:01'], ['y', '00:02']], $h->observed());
        $h->assertReplayStable();
    }

    public function testTimersTakeSecondsIntervalsAndTimes(): void
    {
        $timers = [
            [5, '2026-01-01T00:00:05.000000'],
            [1.5, '2026-01-01T00:00:01.500000'],
            [0.29, '2026-01-01T00:00:00.290000'],
            [0.0000016, '2026-01-01T00:00:00.000002'],
            [new DateInterval('PT2M'), '2026-01-01T00:02:00.000000'],
            [new DateTime('2030-01-01T00:00:00Z'), '2030-01-01T00:00:00.000000'],
            [new DateTimeImmutable('9999-12-31T23:59:59Z'), '9999-12-31T23:59:59.000000'],
        ];
        $h = new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->whenAll(
            array_map(static fn(array $timer) => $ctx->createTimer($timer[0]), $timers),
        )->await());

        $fireAt = array_map(static fn($timer): string => $timer->fireAt->format('Y-m-d\TH:i:s.u'), $h->turn()->actions);

        self::assertSame(array_column($timers, 1), array_values($fireAt));
    }

    /** @return iterable<string, array{Closure(WorkflowContext): mixed}> */
    public static function impossibleTimes(): iterable
    {
        yield 'endless timer' => [static fn(WorkflowContext $ctx) => $ctx->createTimer(INF)];
        yield 'no number' => [static fn(WorkflowContext $ctx) => $ctx->createTimer(NAN)];
        yield 'more seconds than an integer holds' => [static fn(WorkflowContext $ctx) => $ctx->createTimer(1e20)];
        yield 'timer after the year 9999' => [static fn(WorkflowContext $ctx) => $ctx->createTimer(253_402_300_800)];
        yield 'timer before the year 1' => [static fn(WorkflowContext $ctx) => $ctx->createTimer(new DateTimeImmutable('0000-12-31T23:59:59Z'))];
        yield 'negative event timeout' => [static fn(WorkflowContext $ctx) => $ctx->waitForExternalEvent('go', -1)];
        yield 'event timeout after the year 9999' => [static fn(WorkflowContext $ctx) => $ctx->waitForExternalEvent('go', 8_000 * 366 * 86_400)];
    }

    /**
     * @param Closure(WorkflowContext): mixed $wait
     */
    #[DataProvider('impossibleTimes')]
    public function testATimeThatDaprCannotKeepIsRefused(Closure $wait): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ReplayHarness($wait)->turn();
    }

    public function testTheTimeOfTheWorkflowIsThatOfTheTurnNotOfTheEvent(): void
    {
        $times = [];
        new ArrayHistoryExecutor('w')->execute(static function (WorkflowContext $ctx) use (&$times): void {
            $times[] = $ctx->getCurrentDateTime()->format('H:i');
            $ctx->callActivity('A')->await();
            $times[] = $ctx->getCurrentDateTime()->format('H:i');
        }, null, [
            ['type' => 'executionStarted', 'timestamp' => new DateTimeImmutable('2026-01-01T09:00:00Z')],
            self::turnAt('10:00'),
            ['type' => 'taskScheduled', 'taskId' => 1],
            self::turnAt('10:05'),
            [...ReplayHarness::completed(1), 'timestamp' => new DateTimeImmutable('2026-01-01T10:04:00Z')],
        ]);

        self::assertSame(['10:00', '10:05'], $times);
    }

    public function testAScheduledWorkflowStartsAtItsScheduledTime(): void
    {
        $actions = new ArrayHistoryExecutor('w')->execute(
            static fn(WorkflowContext $ctx) => $ctx->callActivity('Log', $ctx->getCurrentDateTime()->format('H:i'))->await(),
            null,
            [self::turnAt('10:00'), ['type' => 'executionStarted', 'scheduledTime' => new DateTimeImmutable('2026-01-01T10:30:00Z')]],
        )->actions;

        self::assertSame('10:30', $actions[1]->input);
    }

    public function testTimeNeverGoesBack(): void
    {
        $workflow = static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): void {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            $a->await();
            $b->await();
            $seen[] = $ctx->isReplaying();
            $ctx->createTimer(60)->await();
        };

        $olderResultIsAwaitedLast = new ReplayHarness($workflow);
        $olderResultIsAwaitedLast->turn();
        $olderResultIsAwaitedLast->turn([ReplayHarness::completed(2)]);
        $timer = $olderResultIsAwaitedLast->turn([ReplayHarness::completed(1)])->actions[3];
        self::assertSame('00:03', $timer->fireAt->format('H:i'));
        self::assertSame([false], $olderResultIsAwaitedLast->observed());

        $clockOfTheSidecarIsBehind = new ReplayHarness($workflow);
        $clockOfTheSidecarIsBehind->turn();
        $clockOfTheSidecarIsBehind->turn([ReplayHarness::completed(1)], '2026-01-01T00:02:00Z');
        $timer = $clockOfTheSidecarIsBehind->turn([ReplayHarness::completed(2)], '2026-01-01T00:01:00Z')->actions[3];
        self::assertSame('00:03', $timer->fireAt->format('H:i'));
        self::assertSame([false], $clockOfTheSidecarIsBehind->observed());
    }

    public function testAResultFromASuspensionCountsFromTheResume(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): void {
            $ctx->callActivity('A')->await();
            $seen[] = [$ctx->getCurrentDateTime()->format('H:i'), $ctx->isReplaying()];
            $ctx->callActivity('B')->await();
        });
        $h->turn();
        $h->turn([ReplayHarness::suspended()]);
        $h->turn([ReplayHarness::completed(1)]);
        $h->turn([ReplayHarness::resumed()]);

        self::assertSame([['00:03', false]], $h->observed());
    }

    public function testTheClockAndTheReplayFlagFollowTheEventThatEndedTheWait(): void
    {
        $seen = [];
        $workflow = static function (WorkflowContext $ctx) use (&$seen): void {
            $look = static function (string $when) use ($ctx, &$seen): void {
                $seen[$when] = [$ctx->getCurrentDateTime()->format('H:i'), $ctx->isReplaying()];
            };
            $look('start');
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            $ctx->whenAny([$a, $b])->await();
            $look('any');
            $ctx->whenAll([$a, $b])->await();
            $look('all');
            $a->await(); // it is older than the clock now
            $look('again');
        };
        $started = [self::turnAt('10:00'), ['type' => 'executionStarted', 'name' => 'W']];

        new ArrayHistoryExecutor('w')->execute($workflow, null, [], $started);
        self::assertSame(['start' => ['10:00', false]], $seen);

        new ArrayHistoryExecutor('w')->execute($workflow, null, [
            ...$started,
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'A'],
            ['type' => 'taskScheduled', 'taskId' => 2, 'name' => 'B'],
            self::turnAt('10:05'),
            ReplayHarness::completed(1),
        ], [self::turnAt('10:09'), ReplayHarness::completed(2)]);
        self::assertSame([
            'start' => ['10:00', true],
            'any' => ['10:05', true],
            'all' => ['10:09', false],
            'again' => ['10:09', false],
        ], $seen);
    }

    /**
     * Workflows use them as keys, so a new release of the SDK must not derive others.
     */
    public function testARunningInstanceKeepsItsRandomIdsWhenTheSdkIsUpdated(): void
    {
        $actions = new ArrayHistoryExecutor('order-1')->execute(static fn(WorkflowContext $ctx) => $ctx->callActivity('Use', [
            $ctx->getRandomId('payment'),
            $ctx->getRandomId('payment'),
        ])->await(), null)->actions;

        self::assertSame([
            '7c8cf29399603d427dc7224930884db26d7db0065c61c6e06ef0d3d378765d66',
            'fa451f2c35e439d19bb7d35f3dddef6a1c75d3200953c770a9ae4ddb1721220b',
        ], $actions[1]->input);
    }

    /** @return iterable<string, array{Closure(WorkflowContext): mixed}> */
    public static function continuations(): iterable
    {
        yield 'with work and a status that belong to the old run' => [static function (WorkflowContext $ctx): void {
            $ctx->setCustomStatus('discarded');
            $ctx->callActivity('Discarded');
            $ctx->continueAsNew('next');
        }];
        yield 'in a workflow that catches every error' => [static function (WorkflowContext $ctx): string {
            try {
                $ctx->continueAsNew('next');
            } catch (RuntimeException) {
            }

            return 'finished anyway';
        }];
        yield 'twice' => [static function (WorkflowContext $ctx): void {
            try {
                $ctx->continueAsNew('next');
            } catch (RuntimeException) {
                $ctx->continueAsNew('second');
            }
        }];
    }

    /**
     * @param Closure(WorkflowContext): mixed $workflow
     */
    #[DataProvider('continuations')]
    public function testContinueAsNewIsTheOnlyAnswerOfItsTurn(Closure $workflow): void
    {
        $turn = new ReplayHarness($workflow)->turn();

        self::assertEquals([0 => new ContinueAsNew('next')], $turn->actions);
        self::assertNull($turn->customStatus);
    }

    /** @return iterable<string, array{list<array<string, mixed>>, array<int, OrchestrationAction>}> */
    public static function phases(): iterable
    {
        $event = ReplayHarness::eventRaised('go', 'e');
        $done = [1 => new CompleteOrchestration('e')];
        $terminated = ['type' => 'executionTerminated', 'output' => 'stopped'];

        yield 'suspended' => [[ReplayHarness::suspended(), $event], []];
        yield 'suspended twice and resumed once' => [[ReplayHarness::suspended(), $event, ReplayHarness::suspended(), ReplayHarness::resumed()], $done];
        yield 'resumed without a suspension' => [[ReplayHarness::resumed(), $event], $done];
        yield 'terminated while suspended' => [[ReplayHarness::suspended(), $event, $terminated], [new TerminateOrchestration('stopped')]];
        yield 'suspended after its termination' => [[$terminated, ReplayHarness::suspended()], [new TerminateOrchestration('stopped')]];
    }

    /**
     * @param list<array<string, mixed>> $events
     * @param array<int, OrchestrationAction> $actions
     */
    #[DataProvider('phases')]
    public function testDaprSuspendsResumesAndTerminatesTheWorkflow(array $events, array $actions): void
    {
        $h = new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->waitForExternalEvent('go')->await());

        self::assertEquals($actions, $h->turn($events)->actions);
    }

    public function testASuspendedWorkflowPublishesItsStatusButStartsNothing(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): void {
            $ctx->setCustomStatus('seen while suspended');
            $ctx->callActivity('A')->await();
        });

        $suspended = $h->turn([ReplayHarness::suspended()]);
        self::assertSame([[], 'seen while suspended'], [$suspended->actions, $suspended->customStatus]);
        self::assertSame('A', $h->turn([ReplayHarness::resumed()])->actions[1]->name);
        $h->assertReplayStable();
    }

    /** @return array<string, mixed> */
    private static function turnAt(string $time): array
    {
        return ['type' => 'workflowStarted', 'timestamp' => new DateTimeImmutable("2026-01-01T{$time}:00Z")];
    }
}
