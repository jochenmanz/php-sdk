<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\ExternalEventTimeoutException;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateEventTimeout;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use PHPUnit\Framework\TestCase;

final class WhenAllTest extends TestCase
{
    public function testWhenAllReturnsResultsKeyedByInputKeysWhateverTheCompletionOrder(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $tasks = [];
            foreach (['b', 'a', 'c'] as $key) {
                $tasks[$key] = $ctx->callActivity('Ship', $key);
            }
            $results = $ctx->whenAll($tasks)->await();
            $seen[] = $results;

            return $results;
        });

        $first = $harness->turn();
        $second = $harness->turn([ReplayHarness::completed(3, 'rc')]);
        $third = $harness->turn([ReplayHarness::completed(2, 'ra')]);
        $last = $harness->turn([ReplayHarness::completed(1, 'rb')]);

        $this->assertEquals(
            [
                1 => new ScheduleTask('Ship', 'b', $first->actions[1]->taskExecutionId),
                2 => new ScheduleTask('Ship', 'a', $first->actions[2]->taskExecutionId),
                3 => new ScheduleTask('Ship', 'c', $first->actions[3]->taskExecutionId),
            ],
            $first->actions,
        );
        $this->assertSame([], $second->actions);
        $this->assertSame([], $third->actions);
        $this->assertSame([4], array_keys($last->actions));
        $this->assertInstanceOf(CompleteOrchestration::class, $last->actions[4]);
        $this->assertSame(['b' => 'rb', 'a' => 'ra', 'c' => 'rc'], $last->actions[4]->result);
        $this->assertSame([['b' => 'rb', 'a' => 'ra', 'c' => 'rc']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllOverPartiallyCompletedFanOutStaysPendingAtEveryCut(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $tasks = [];
            for ($i = 1; $i <= 4; $i++) {
                $tasks[] = $ctx->callActivity('Work', $i);
            }
            $seen[] = $ctx->whenAll($tasks)->await();
        });

        $started = $harness->turn();
        $partial = $harness->turn([ReplayHarness::completed(4, 'd'), ReplayHarness::completed(2, 'b')]);
        $more = $harness->turn([ReplayHarness::completed(1, 'a')]);
        $done = $harness->turn([ReplayHarness::completed(3, 'c')]);

        $this->assertCount(4, $started->actions);
        $this->assertSame([], $partial->actions);
        $this->assertSame([], $more->actions);
        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($done->actions));
        $this->assertSame([['a', 'b', 'c', 'd']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllFailsFastWithAPendingSibling(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $tasks = [$ctx->callActivity('A'), $ctx->callActivity('B'), $ctx->callActivity('C')];
            try {
                $ctx->whenAll($tasks)->await();
            } catch (TaskFailedException $e) {
                $seen[] = [$e->taskName, $e->errorType];
            }

            return 'recovered';
        });

        $harness->turn();
        $harness->turn([ReplayHarness::completed(3, 'c')]);
        $failed = $harness->turn([ReplayHarness::failed(2, 'BFailed', 'no')]);

        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($failed->actions));
        $this->assertSame('recovered', $failed->actions[4]->result);
        $this->assertSame([['B', 'BFailed']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllFailsWithTheEarliestFailureInHistoryOrderNotArrayOrder(): void
    {
        $failing = static function (string $first, string $second): ReplayHarness {
            $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
                try {
                    $ctx->whenAll([$ctx->callActivity('A'), $ctx->callActivity('B')])->await();
                } catch (TaskFailedException $e) {
                    $seen[] = $e->errorType;
                }
            });
            $harness->turn();
            $failures = ['A' => ReplayHarness::failed(1, 'FailA'), 'B' => ReplayHarness::failed(2, 'FailB')];
            $harness->turn([$failures[$first], $failures[$second]]);

            return $harness;
        };

        $bFirst = $failing('B', 'A');
        $aFirst = $failing('A', 'B');

        $this->assertSame(['FailB'], $bFirst->observed());
        $this->assertSame(['FailA'], $aFirst->observed());
        $bFirst->assertReplayStable();
        $aFirst->assertReplayStable();
    }

    public function testWhenAllIgnoresASiblingThatCompletesAfterTheFailure(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $slow = $ctx->callActivity('Slow');
            $bad = $ctx->callActivity('Bad');
            try {
                $ctx->whenAll([$slow, $bad])->await();
            } catch (TaskFailedException $e) {
                $seen[] = 'failed:' . $e->taskName;
            }
            $seen[] = $ctx->callActivity('Recover')->await();
        });

        $harness->turn();
        $failed = $harness->turn([ReplayHarness::failed(2)]);
        $late = $harness->turn([ReplayHarness::completed(1, 'late')]);
        $done = $harness->turn([ReplayHarness::completed(3, 'recovered')]);

        $this->assertSame('Recover', $failed->actions[3]->name);
        $this->assertSame([], $late->actions);
        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($done->actions));
        $this->assertSame(['failed:Bad', 'recovered'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllRethrowsAnEventWaitTimeoutUnchanged(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            try {
                $ctx->whenAll([$ctx->waitForExternalEvent('go', 30), $ctx->callActivity('Work')])->await();
            } catch (ExternalEventTimeoutException $e) {
                $seen[] = $e->eventName;
            }
        });

        $started = $harness->turn();
        $harness->turn([ReplayHarness::timerFired(1)]);

        $this->assertSame([CreateEventTimeout::class, ScheduleTask::class], ReplayHarness::actionClasses($started->actions));
        $this->assertSame(['go'], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllOfNothingResolvesImmediately(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $seen[] = $ctx->whenAll([])->await();

            return 'done';
        });

        $result = $harness->turn();

        $this->assertSame([CompleteOrchestration::class], ReplayHarness::actionClasses($result->actions));
        $this->assertSame([1], array_keys($result->actions));
        $this->assertSame([[]], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllMixesEveryTaskKind(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $results = $ctx->whenAll([
                'activity' => $ctx->callActivity('Work'),
                'child' => $ctx->callChildWorkflow('Sub'),
                'timer' => $ctx->createTimer(10),
                'event' => $ctx->waitForExternalEvent('go', 60),
            ])->await();
            $seen[] = $results;
        });

        $started = $harness->turn();
        $harness->turn([ReplayHarness::eventRaised('go', 'e'), ReplayHarness::childCompleted(2, 'c')]);
        $harness->turn([ReplayHarness::timerFired(3), ReplayHarness::completed(1, 'a')]);

        $this->assertSame(
            [ScheduleTask::class, CreateChildWorkflow::class, CreateTimer::class, CreateEventTimeout::class],
            ReplayHarness::actionClasses($started->actions),
        );
        $this->assertSame([['activity' => 'a', 'child' => 'c', 'timer' => null, 'event' => 'e']], $harness->observed());
        $harness->assertReplayStable();
    }

    public function testWhenAllFailureThroughAnOverlappingCompositeIsTheSameExceptionInstance(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx, mixed $input, ArrayObject $seen) {
            $a = $ctx->callActivity('A');
            $wrapped = $ctx->whenAll([$a]);

            try {
                $ctx->whenAll([$wrapped, $a])->await();
            } catch (TaskFailedException $e) {
                $seen[] = [$e->errorType, $e === $a->getException(), $e === $wrapped->getException()];
            }
        });

        $harness->turn();
        $harness->turn([ReplayHarness::failed(1, 'AFailed')]);

        $this->assertSame([['AFailed', true, true]], $harness->observed());
        $harness->assertReplayStable();
    }
}
