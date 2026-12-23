<?php

declare(strict_types=1);

use Dapr\Grpc\Internal\Codec;
use Dapr\Mocks\ReplayHarness;
use Dapr\Workflow\Runtime\Action\ContinueAsNew;
use Dapr\Workflow\Runtime\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflow;
use Dapr\Workflow\Runtime\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Runtime\Action\OrchestrationAction;
use Dapr\Workflow\Runtime\Action\PostponeContinueAsNew;
use Dapr\Workflow\Runtime\Action\ScheduleTask;
use Dapr\Workflow\Runtime\Action\StartIndependentWorkflow;
use Dapr\Workflow\Runtime\History\TimerCreated;
use Dapr\Workflow\Runtime\History\IndependentWorkflowStarted;
use Dapr\Workflow\Runtime\HistoryEventMapper;
use Dapr\Workflow\Runtime\NonDeterministicWorkflowException;
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\WorkflowActionMapper;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Tasks that run in another app, and workflows that run independently of the one that starts them.
 */
class WorkflowAcrossAppsTest extends TestCase
{
    public function testEveryAttemptGoesToTheOtherApp(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): Generator {
            $policy = new RetryPolicy(2, 1);
            yield $ctx->callActivity('A', retryPolicy: $policy, appId: 'shop', appNamespace: 'eu');
            yield $ctx->callChildWorkflow('C', retryPolicy: $policy, appId: 'shop');
        });
        $eu = ['targetAppID' => 'shop', 'targetAppNamespace' => 'eu'];
        $shop = ['targetAppID' => 'shop'];
        self::assertSame([ScheduleTask::class, $eu], self::only($h->turn()->actions));
        self::assertSame([CreateActivityRetryTimer::class, null], self::only($h->turn([ReplayHarness::failed(1)])->actions));
        self::assertSame([ScheduleTask::class, $eu], self::only($h->turn([ReplayHarness::timerFired(2)])->actions));
        self::assertSame([CreateChildWorkflow::class, $shop], self::only($h->turn([ReplayHarness::completed(3)])->actions));
        self::assertSame(
            [CreateChildWorkflowRetryTimer::class, null],
            self::only($h->turn([ReplayHarness::childFailed(4)])->actions),
        );
        self::assertSame([CreateChildWorkflow::class, $shop], self::only($h->turn([ReplayHarness::timerFired(5)])->actions));
        $h->assertReplayStable();
    }

    #[TestWith([null, 'eu'])]
    #[TestWith(['', null])]
    #[TestWith(['shop', ''])]
    public function testAnIncompleteTargetIsRejected(?string $appId, ?string $namespace): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->callActivity('A', appId: $appId, appNamespace: $namespace))
            ->turn();
    }

    public function testAStartedWorkflowKeepsItsIdAndNeedsNoYield(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): Generator {
            $seen[] = $ctx->scheduleNewWorkflow('W', ['n' => 1], startAt: new DateTime('2026-01-02T00:00:00Z'), appId: 'shop');
            $seen[] = $ctx->scheduleNewWorkflow('W', instanceId: 'mine');
            yield $ctx->callActivity('A');
        });
        $actions = $h->turn()->actions;
        self::assertSame([StartIndependentWorkflow::class, StartIndependentWorkflow::class, ScheduleTask::class], ReplayHarness::actionClasses($actions));
        self::assertSame([$actions[1]->instanceId, 'mine'], $h->observed());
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
        $h->turn([ReplayHarness::completed(3)]);
        $h->assertReplayStable();
    }

    public function testARerunKeepsTheIdThatHistoryRecorded(): void
    {
        $workflow = static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): Generator {
            $seen[] = $ctx->scheduleNewWorkflow('W');
            yield $ctx->callActivity('A');
        };
        $original = new ReplayHarness($workflow);
        $original->turn();
        $seen = new ArrayObject();
        $rerun = new \Dapr\Mocks\ArrayHistoryExecutor('another-id', 'another-execution')->execute(
            static fn(WorkflowContext $ctx) => $workflow($ctx, null, $seen),
            null,
            $original->history(),
        );

        self::assertSame($original->observed(), $seen->getArrayCopy());
        self::assertSame([], $rerun->actions);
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

    public function testAStartThatBecameAnActivityIsAMismatch(): void
    {
        $this->expectException(NonDeterministicWorkflowException::class);
        new \Dapr\Mocks\ArrayHistoryExecutor('w')->execute(
            static fn(WorkflowContext $ctx) => yield $ctx->callActivity('A'),
            null,
            [['type' => 'detachedWorkflowInstanceCreated', 'taskId' => 1, 'instanceId' => 'x']],
        );
    }

    public function testTheHistoryEventIsRead(): void
    {
        $event = new Codec()->decode('HistoryEvent', new Codec()->encode('HistoryEvent', [
            'eventId' => 7,
            'detachedWorkflowInstanceCreated' => ['instanceId' => 'independent-1'],
        ]));

        self::assertEquals(new IndependentWorkflowStarted(7, 'independent-1'), HistoryEventMapper::map($event)->data);
    }

    /**
     * @param array<int, OrchestrationAction> $actions
     *
     * @return array{class-string<OrchestrationAction>, array<string, string>|null} the only action and its router
     */
    private static function only(array $actions): array
    {
        self::assertCount(1, $actions);
        $action = current($actions);
        $router = self::message((int) key($actions), $action)['router'] ?? null;
        unset($router['sourceAppID']);

        return [$action::class, $router];
    }

    /** @return array<string, mixed> */
    private static function message(int $id, OrchestrationAction $action): array
    {
        $codec = new Codec();

        return $codec->decode('WorkflowAction', $codec->encode('WorkflowAction', WorkflowActionMapper::map($id, $action)));
    }
}
