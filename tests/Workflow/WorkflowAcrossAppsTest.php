<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\PostponeContinueAsNew;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Action\StartIndependentWorkflow;
use Dapr\Workflow\Internal\History\HistoryEventMapper;
use Dapr\Workflow\Internal\History\IndependentWorkflowStarted;
use Dapr\Workflow\Internal\History\TimerCreated;
use Dapr\Workflow\Internal\Worker\WorkflowActionMapper;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\WorkflowContext;
use DateTime;
use DateTimeImmutable;
use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tasks that run in another app, and workflows that run independently of the one that starts them.
 */
class WorkflowAcrossAppsTest extends TestCase
{
    public function testEveryAttemptGoesToTheOtherApp(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): Generator {
            $policy = new RetryPolicy(2, 1);
            yield $ctx->callActivity('A', retryPolicy: $policy, appId: 'shop');
            yield $ctx->callChildWorkflow('C', retryPolicy: $policy, appId: 'shop');
        });
        $shop = ['targetAppID' => 'shop'];
        self::assertSame([ScheduleTask::class, $shop], self::only($h->turn()->actions));
        self::assertSame([CreateActivityRetryTimer::class, null], self::only($h->turn([ReplayHarness::failed(1)])->actions));
        self::assertSame([ScheduleTask::class, $shop], self::only($h->turn([ReplayHarness::timerFired(2)])->actions));
        self::assertSame([CreateChildWorkflow::class, $shop], self::only($h->turn([ReplayHarness::completed(3)])->actions));
        self::assertSame(
            [CreateChildWorkflowRetryTimer::class, null],
            self::only($h->turn([ReplayHarness::childFailed(4)])->actions),
        );
        self::assertSame([CreateChildWorkflow::class, $shop], self::only($h->turn([ReplayHarness::timerFired(5)])->actions));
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
        $rerun = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('another-id', 'another-execution')->execute(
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
        $h = new ReplayHarness(static function (WorkflowContext $ctx): Generator {
            $work = $ctx->waitForExternalEvent('work', 60);
            $stop = $ctx->waitForExternalEvent('stop', 60);
            yield $ctx->whenAny([$work, $stop]);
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

    public function testAStartThatBecameAnActivityIsAMismatch(): void
    {
        $this->expectException(NonDeterministicWorkflowException::class);
        new \Dapr\Tests\Mocks\ArrayHistoryExecutor('w')->execute(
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
