<?php

declare(strict_types=1);

use Dapr\Mocks\ReplayHarness;
use Dapr\Workflow\Runtime\Action\CompleteOrchestration;
use Dapr\Workflow\Runtime\ExternalEventTimeoutException;
use Dapr\Workflow\Runtime\NonDeterministicWorkflowException;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\TestCase;

final class WorkflowTurnTest extends TestCase
{
    public function testCleanupOnlyRunsOnLogicalExit(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) {
            try {
                yield $ctx->callActivity('A');
                yield $ctx->callActivity('B');
            } finally {
                $ctx->setCustomStatus('cleanup');
                yield $ctx->callActivity('Cleanup');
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
            yield $a;
            yield $b;
            $seen[] = $ctx->isReplaying();
            yield $ctx->createTimer(60);
        });
        $h->turn();
        $h->turn([ReplayHarness::completed(2)]);
        $r = $h->turn([ReplayHarness::completed(1)]);
        self::assertSame('00:03', $r->actions[3]->fireAt->format('H:i'));
        self::assertSame([false], $h->observed());
    }

    public function testReversedNestedWaitsKeepTheirOwnDeadlines(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) {
            $a = $ctx->waitForExternalEvent('go', 10);
            $b = $ctx->waitForExternalEvent('GO', 30);
            try {
                yield $ctx->whenAll([$ctx->whenAll([$b]), $a]);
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

    public function testReversedWaitsWithEnoughBufferedEventsDoNotAllocateTimers(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) {
            $a = $ctx->waitForExternalEvent('go', 10);
            $b = $ctx->waitForExternalEvent('GO', 30);
            yield $ctx->whenAll([$b, $a]);
            yield $ctx->callActivity('Next');
        });
        $turn = $h->turn([ReplayHarness::eventRaised('go'), ReplayHarness::eventRaised('go')]);
        self::assertSame([1], array_keys($turn->actions));
        self::assertSame('Next', $turn->actions[1]->name);
        $h->assertReplayStable();
    }

    public function testCleanupFailuresOnlyFailTheTurnThatExits(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx) {
            try {
                yield $ctx->callActivity('A');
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
                yield $ctx->callActivity($name);
            } catch (Throwable) {
                return 'success';
            }
        });
        $h->turn();
        $name = 'b';
        $this->expectException(NonDeterministicWorkflowException::class);
        $h->turn([ReplayHarness::completed(1)]);
    }

    public function testRemovedLastActivityCannotBeReplacedByCompletion(): void
    {
        $removed = false;
        $h = new ReplayHarness(static function (WorkflowContext $ctx) use (&$removed) {
            if (!$removed) {
                yield $ctx->callActivity('A');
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
                new ReplayHarness(static fn(WorkflowContext $ctx) => yield $ctx->createTimer($delay))->turn();
                self::fail('Invalid delay accepted');
            } catch (InvalidArgumentException $expected) {
                self::assertStringContainsString('timer', $expected->getMessage());
            }
        }
    }
}
