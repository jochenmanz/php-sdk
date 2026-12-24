<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow\Internal\Worker;

use ArrayObject;
use DomainException;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\ExternalEventTimeoutException;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\WorkflowContext;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class WorkflowTurnTest extends TestCase
{
    public function testCleanupOnlyRunsOnLogicalExit(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) {
            try {
                $ctx->callActivity('A')->await();
                $ctx->callActivity('B')->await();
            } finally {
                $ctx->setCustomStatus('cleanup');
                $ctx->callActivity('Cleanup')->await();
            }
        });
        $first = $h->turn();
        self::assertSame(['A'], array_column($first->actions, 'name'));
        self::assertNull($first->customStatus);
        self::assertSame(['B'], array_column($h->turn([ReplayHarness::completed(1)])->actions, 'name'));
        self::assertSame(['Cleanup'], array_column($h->turn([ReplayHarness::completed(2)])->actions, 'name'));
        self::assertInstanceOf(CompleteOrchestration::class, $h->turn([ReplayHarness::completed(3)])->actions[4]);
        $h->assertReplayStable();
    }

    public function testEarlierCompletionDoesNotRewindTimeOrReplayPhase(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $b = $ctx->callActivity('B');
            $a->await();
            $b->await();
            $seen[] = $ctx->isReplaying();
            $ctx->createTimer(60)->await();
        });
        $h->turn();
        $h->turn([ReplayHarness::completed(2)]);
        $r = $h->turn([ReplayHarness::completed(1)]);
        self::assertSame('00:03', $r->actions[3]->fireAt->format('H:i'));
        self::assertSame([false], $h->observed());
    }

    public function testLaterHistoryWithAnEarlierTimestampKeepsTheLatestTimeAndAdvancesReplay(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen) {
            $ctx->callActivity('A')->await();
            $ctx->callActivity('B')->await();
            $seen[] = $ctx->isReplaying();
            $ctx->createTimer(1)->await();
        });
        $h->turn([], '2026-01-01T00:00:00Z');
        $h->turn([ReplayHarness::completed(1)], '2026-01-01T00:02:00Z');
        $turn = $h->turn([ReplayHarness::completed(2)], '2026-01-01T00:01:00Z');
        self::assertSame('00:02:01', $turn->actions[3]->fireAt->format('H:i:s'));
        self::assertSame([false], $h->observed());
    }

    public function testReversedNestedWaitsKeepTheirOwnDeadlines(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) {
            $a = $ctx->waitForExternalEvent('go', 10);
            $b = $ctx->waitForExternalEvent('GO', 30);
            try {
                $ctx->whenAll([$ctx->whenAll([$b]), $a])->await();
            } catch (ExternalEventTimeoutException) {
                return 'expired';
            }
        });
        $turn = $h->turn([ReplayHarness::eventRaised('go')]);
        $ten = array_filter($turn->actions, static fn($timer) => $timer->fireAt->format('s') === '10');
        self::assertCount(1, $ten);
        $result = $h->turn([ReplayHarness::timerFired(array_key_first($ten))]);
        self::assertSame('expired', array_first($result->actions)->result);
        $h->assertReplayStable();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([null])]
    #[\PHPUnit\Framework\Attributes\TestWith([30])]
    public function testReversedWaitsWithEnoughBufferedEventsDoNotAllocateTimers(?int $timeout): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) use ($timeout) {
            $a = $ctx->waitForExternalEvent('go', 10);
            $b = $ctx->waitForExternalEvent('GO', $timeout);
            $ctx->whenAll([$b, $a])->await();
            $ctx->callActivity('Next')->await();
        });
        $turn = $h->turn([ReplayHarness::eventRaised('go'), ReplayHarness::eventRaised('go')]);
        self::assertSame([1], array_keys($turn->actions));
        self::assertSame('Next', $turn->actions[1]->name);
        $h->assertReplayStable();
    }

    public function testCompletedWaitReleasesItsReservationWhenItTakesAnEarlierEvent(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) {
            $first = $ctx->waitForExternalEvent('go');
            $ctx->callActivity('Prepare')->await();
            $second = $ctx->waitForExternalEvent('go', 10);
            $ctx->whenAll([$second, $first])->await();
            $ctx->callActivity('Next')->await();
        });
        $h->turn();
        $turn = $h->turn([ReplayHarness::eventRaised('go'), ReplayHarness::eventRaised('go'), ReplayHarness::completed(1)]);
        self::assertSame([2], array_keys($turn->actions));
        self::assertSame('Next', $turn->actions[2]->name);
        $h->assertReplayStable();
    }

    public function testATimeoutReleasesItsPlaceBeforeAnotherWaitJoins(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) {
            $first = $ctx->waitForExternalEvent('go', 5);
            $ctx->callActivity('Prepare')->await();
            $second = $ctx->waitForExternalEvent('go', 10);
            try {
                $first->await();
            } catch (ExternalEventTimeoutException) {
                $third = $ctx->waitForExternalEvent('go');
                $fourth = $ctx->waitForExternalEvent('go');
                $ctx->whenAll([$third, $fourth, $second])->await();
            }
        });
        $h->turn();
        $turn = $h->turn([
            ReplayHarness::timerFired(1),
            ReplayHarness::eventRaised('go'),
            ReplayHarness::eventRaised('go'),
            ReplayHarness::completed(2),
        ]);
        self::assertSame([3], array_keys($turn->actions));
        self::assertSame('00:01:10', $turn->actions[3]->fireAt->format('H:i:s'));
        $h->turn([ReplayHarness::eventRaised('go')]);
        $h->assertReplayStable();
    }

    public function testCleanupFailuresOnlyFailTheTurnThatExits(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) {
            try {
                $ctx->callActivity('A')->await();
            } finally {
                throw new RuntimeException('cleanup failed');
            }
        });
        self::assertSame('A', $h->turn()->actions[1]->name);
        $this->expectExceptionMessage('cleanup failed');
        $h->turn([ReplayHarness::completed(1)]);
    }

    public function testCatchingAMismatchCannotCompleteTheWorkflow(): void
    {
        $name = 'a';
        $h = new ReplayHarness(static function (WorkflowContext $ctx) use (&$name) {
            try {
                $ctx->callActivity($name)->await();
            } catch (Throwable) {
                return 'success';
            }
        });
        $h->turn();
        $name = 'b';
        $this->expectException(NonDeterministicWorkflowException::class);
        $h->turn([ReplayHarness::completed(1)]);
    }

    public function testAMismatchCountsAlthoughTheWorkflowThrowsAnExceptionOfItsOwn(): void
    {
        $name = 'a';
        $h = new ReplayHarness(static function (WorkflowContext $ctx) use (&$name) {
            try {
                $ctx->callActivity($name)->await();
            } catch (Throwable $failure) {
                throw new DomainException('The order failed', previous: $failure);
            }
        });
        $h->turn();
        $name = 'b';
        // Independent workflows start with every other failure
        $this->expectException(NonDeterministicWorkflowException::class);
        $h->turn([ReplayHarness::completed(1)]);
    }

    public function testRemovedLastActivityCannotBeReplacedByCompletion(): void
    {
        $removed = false;
        $h = new ReplayHarness(static function (WorkflowContext $ctx) use (&$removed) {
            if (!$removed) {
                $ctx->callActivity('A')->await();
            }
        });
        $h->turn();
        $removed = true;
        $this->expectException(NonDeterministicWorkflowException::class);
        $h->turn([ReplayHarness::completed(1)]);
    }

    public function testInvalidDelaysDoNotBecomeImmediateTimers(): void
    {
        foreach ([INF, NAN, 1e20, 253402300800] as $delay) {
            try {
                new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->createTimer($delay)->await())->turn();
                self::fail('Invalid delay accepted');
            } catch (InvalidArgumentException $expected) {
                self::assertStringContainsString('timer', $expected->getMessage());
            }
        }
    }
}
