<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\HistoryPropagation;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\PostponeContinueAsNew;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Action\StartIndependentWorkflow;
use Dapr\Workflow\Internal\History\HistoryEventMapper;
use Dapr\Workflow\Internal\History\TimerCreated;
use Dapr\Workflow\Internal\Worker\WorkflowActionMapper;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\WorkflowContext;
use DateTime;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tasks that run in another app, and workflows that run independently of the one that starts them.
 */
class WorkflowAcrossAppsTest extends TestCase
{
    public function testEveryAttemptGoesToTheOtherAppWithTheHistory(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): void {
            $options = ['retryPolicy' => new RetryPolicy(2, 1), 'appId' => 'shop', 'propagateHistory' => HistoryPropagation::Lineage];
            $ctx->callActivity('A', ...$options)->await();
            $ctx->callChildWorkflow('C', ...$options)->await();
        });
        $toShop = ['shop', HistoryPropagation::Lineage];
        foreach ([
            [[], ScheduleTask::class, $toShop],
            [[ReplayHarness::failed(1)], CreateActivityRetryTimer::class, [null, null]],
            [[ReplayHarness::timerFired(2)], ScheduleTask::class, $toShop],
            [[ReplayHarness::completed(3)], CreateChildWorkflow::class, $toShop],
            [[ReplayHarness::childFailed(4)], CreateChildWorkflowRetryTimer::class, [null, null]],
            [[ReplayHarness::timerFired(5)], CreateChildWorkflow::class, $toShop],
        ] as [$events, $class, $target]) {
            $actions = $h->turn($events)->actions;
            self::assertSame([$class], ReplayHarness::actionClasses($actions));
            $action = array_first($actions);
            $router = self::message((int) array_key_first($actions), $action)['router'] ?? null;
            self::assertSame($target, [$router['targetAppID'] ?? null, $action->propagation ?? null]);
        }
        $h->assertReplayStable();
    }

    #[TestWith([['appId' => '']])]
    #[TestWith([['instanceId' => '']])]
    #[TestWith([['startAt' => new DateTimeImmutable('+10000-01-01')]])]
    public function testUnusableOptionsAreRejected(array $options): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->scheduleNewWorkflow('W', ...$options))->turn();
    }

    public function testAStartedWorkflowKeepsItsIdAndNeedsNoYield(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): void {
            $seen[] = $ctx->scheduleNewWorkflow('W', ['n' => 1], startAt: new DateTime('2026-01-02T00:00:00Z'), appId: 'shop');
            $seen[] = $ctx->scheduleNewWorkflow('W', instanceId: 'mine');
            $seen[] = $ctx->scheduleNewWorkflow('W');
            $ctx->callActivity('A')->await();
        });
        $actions = $h->turn()->actions;
        self::assertSame([...array_fill(0, 3, StartIndependentWorkflow::class), ScheduleTask::class], ReplayHarness::actionClasses($actions));
        self::assertSame([$actions[1]->instanceId, 'mine', $actions[3]->instanceId], $h->observed());
        self::assertNotSame($actions[1]->instanceId, $actions[3]->instanceId, 'Dapr would drop the second one');
        self::assertStringStartsWith('independent-', $actions[1]->instanceId);
        self::assertEquals(
            [
                'instanceId' => $actions[1]->instanceId,
                'name' => 'W',
                'input' => ['value' => '{"n":1}'],
                'scheduledStartTimestamp' => ['seconds' => 1_767_312_000, 'nanos' => 0],
                'tags' => [],
            ],
            self::message(1, $actions[1])['createDetachedWorkflow'],
        );
        $h->turn([ReplayHarness::completed(4)]);
        $h->assertReplayStable();
    }

    public function testStartsAreSavedBeforeTheWorkflowContinuesAsNew(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): void {
            $ctx->callActivity('Dropped');
            $ctx->scheduleNewWorkflow('W');
            $ctx->setCustomStatus('looping');
            $ctx->continueAsNew('next');
        });
        $first = $h->turn();
        self::assertSame([2 => StartIndependentWorkflow::class, 3 => PostponeContinueAsNew::class], array_map(get_class(...), $first->actions));
        self::assertSame('looping', $first->customStatus);
        $timer = self::message(3, $first->actions[3])['createTimer'];
        self::assertSame('continue-as-new', $timer['name']);
        $recorded = HistoryEventMapper::map(['eventId' => 3, 'timerCreated' => $timer])->data;
        self::assertEquals(new TimerCreated(3, 'continue-as-new'), $recorded);

        self::assertEquals([new ContinueAsNew('next')], $h->turn([ReplayHarness::timerFired(3)])->actions);
    }

    /**
     * Dapr repeats a turn that it could not dispatch or save completely, and may have kept a part of it.
     *
     * @param array<string, mixed> $kept
     */
    #[TestWith([['type' => 'timerCreated', 'taskId' => 2, 'origin' => 'continue-as-new']])]
    #[TestWith([['type' => 'timerFired', 'taskId' => 2]])]
    public function testARepeatedTurnPostponesWithANewTimer(array $kept): void
    {
        $result = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('w')->execute(static function (WorkflowContext $ctx): void {
            $ctx->scheduleNewWorkflow('W');
            $ctx->continueAsNew('next');
        }, null, [['type' => 'executionStarted', 'name' => 'W'], $kept]);

        self::assertSame(
            [1 => StartIndependentWorkflow::class, 3 => PostponeContinueAsNew::class],
            array_map(get_class(...), $result->actions),
        );
    }

    public function testAnEventBetweenTheTwoTurnsIsCarriedOver(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): void {
            $work = $ctx->waitForExternalEvent('work', 60);
            $stop = $ctx->waitForExternalEvent('stop', 60);
            $ctx->whenAny([$work, $stop])->await();
            $ctx->scheduleNewWorkflow('Process');
            $ctx->continueAsNew(null);
        });
        $timer = array_key_last($h->turn([ReplayHarness::eventRaised('work')])->actions);
        $h->turn([ReplayHarness::eventRaised('stop')]);
        [$continuation] = $h->turn([ReplayHarness::timerFired($timer)])->actions;

        self::assertInstanceOf(ContinueAsNew::class, $continuation);
        self::assertSame(['stop'], array_map(static fn($event) => $event->data->name, $continuation->carriedEvents));
    }

    public function testAWorkflowThatFailsStillStartsTheOthers(): void
    {
        $registry = new \Dapr\Workflow\Registry()->workflow('W', static function (WorkflowContext $ctx): void {
            $ctx->scheduleNewWorkflow('Refund');
            $ctx->callActivity('Dropped');

            throw new RuntimeException('no');
        });
        $codec = new Codec();
        $result = new \Dapr\Workflow\Internal\Worker\LocalExecutor($registry, new \Psr\Log\NullLogger())->execute($codec->encode(
            'WorkItem',
            ['workflowRequest' => ['instanceId' => 'w', 'newEvents' => [['executionStarted' => ['name' => 'W']]]]],
        ));
        [$start, $failure] = $codec->decode('WorkflowResponse', (string) $result?->message)['actions'];

        self::assertSame([1, 'Refund'], [$start['id'], $start['createDetachedWorkflow']['name']]);
        self::assertSame([3, 'no'], [$failure['id'], $failure['completeWorkflow']['failureDetails']['errorMessage']]);
    }

    /** @return array<string, mixed> */
    private static function message(int $id, OrchestrationAction $action): array
    {
        $codec = new Codec();

        return $codec->decode('WorkflowAction', $codec->encode('WorkflowAction', WorkflowActionMapper::map($id, $action)));
    }
}
