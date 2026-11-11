<?php

declare(strict_types=1);

use Dapr\Mocks\ReplayHarness;
use Dapr\Mocks\TestableTaskHubGrpcWorker;
use Dapr\Workflow\Proto;
use Dapr\Workflow\Runtime\Action;
use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\History;
use Dapr\Workflow\Runtime\HistoryEventMapper;
use Dapr\Workflow\Runtime\OrchestrationExecutor;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkflowContext;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Mocks/ReplayHarness.php';

/**
 * Task execution ID (spec 002, B6): derived on the orchestrator side, sent on `ScheduleTaskAction`
 * and read back through `ActivityContext::getTaskExecutionId()`.
 */
// @mago-expect lint:too-many-methods — one test per rule of the task execution ID contract
class WorkflowTaskExecutionIdTest extends TestCase
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    public function testActivityActionCarriesAUuidTaskExecutionId(): void
    {
        $actions = $this->scheduleTwoActivities('wf-1', 'exec-1');

        $this->assertMatchesRegularExpression(self::UUID_PATTERN, $actions[1]->taskExecutionId);
    }

    public function testDerivedIdIsAVersion8UuidWithTheRfcVariant(): void
    {
        // Version nibble 8 (custom data, RFC 9562) and variant 10xx, whatever the hash bytes are.
        foreach (range(1, 40) as $number) {
            $id = $this->scheduleTwoActivities("wf-{$number}", "exec-{$number}")[1]->taskExecutionId;

            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-8[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
                $id,
            );
        }
    }

    public function testTwoActivityCallsInOneTurnGetDifferentIds(): void
    {
        $actions = $this->scheduleTwoActivities('wf-1', 'exec-1');

        $this->assertNotSame($actions[1]->taskExecutionId, $actions[2]->taskExecutionId);
    }

    public function testSameInstanceExecutionAndSequenceIdGiveTheSameId(): void
    {
        $first = $this->scheduleTwoActivities('wf-1', 'exec-1');
        $second = $this->scheduleTwoActivities('wf-1', 'exec-1');

        $this->assertSame($first[1]->taskExecutionId, $second[1]->taskExecutionId);
        $this->assertSame($first[2]->taskExecutionId, $second[2]->taskExecutionId);
    }

    public function testContinueAsNewGenerationGetsDifferentIdsForTheSameSequenceIds(): void
    {
        $generation1 = $this->scheduleTwoActivities('wf-1', 'exec-1');
        $generation2 = $this->scheduleTwoActivities('wf-1', 'exec-2');

        $this->assertNotSame($generation1[1]->taskExecutionId, $generation2[1]->taskExecutionId);
        $this->assertNotSame($generation1[2]->taskExecutionId, $generation2[2]->taskExecutionId);
    }

    public function testDifferentInstancesGetDifferentIds(): void
    {
        $one = $this->scheduleTwoActivities('wf-1', 'exec-1');
        $other = $this->scheduleTwoActivities('wf-2', 'exec-1');

        $this->assertNotSame($one[1]->taskExecutionId, $other[1]->taskExecutionId);
    }

    public function testBoundaryShiftBetweenInstanceAndExecutionIdDoesNotCollide(): void
    {
        $one = $this->scheduleTwoActivities('wf-1', 'a-exec');
        $other = $this->scheduleTwoActivities('wf-1a', '-exec');

        $this->assertNotSame($one[1]->taskExecutionId, $other[1]->taskExecutionId);
    }

    public function testExecutorWithoutAnExecutionIdStillDerivesAnId(): void
    {
        $result = new OrchestrationExecutor('wf-1')->execute(static function (WorkflowContext $ctx): void {
            $ctx->callActivity('Charge');
        }, null);

        $this->assertMatchesRegularExpression(self::UUID_PATTERN, $result->actions[1]->taskExecutionId);
    }

    public function testTheIdIsStableAcrossReplaysOfEveryTurn(): void
    {
        $harness = new ReplayHarness(static function (WorkflowContext $ctx) {
            $reserve = $ctx->callActivity('Reserve');
            $charge = $ctx->callActivity('Charge');
            yield $reserve;
            $ship = $ctx->callActivity('Ship');

            return yield $ctx->whenAll([$charge, $ship]);
        }, executionId: 'exec-7');

        $first = $harness->turn();
        $harness->turn([ReplayHarness::completed(1)]);
        $harness->turn([ReplayHarness::completed(3, 'shipped'), ReplayHarness::completed(2, 'charged')]);

        $this->assertMatchesRegularExpression(self::UUID_PATTERN, $first->actions[1]->taskExecutionId);
        $harness->assertReplayStable();
    }

    public function testTheIdTheSidecarRecordedInHistoryOverridesTheDerivedValue(): void
    {
        $history = [
            ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Charge', 'taskExecutionId' => 'recorded-by-daprd'],
            ['type' => 'taskScheduled', 'taskId' => 2, 'name' => 'Ship', 'taskExecutionId' => ''],
            ['type' => 'taskScheduled', 'taskId' => 3, 'name' => 'Notify'],
            ['type' => 'taskScheduled', 'taskId' => 4, 'name' => 'Audit', 'taskExecutionId' => '0'],
        ];
        $executor = new OrchestrationExecutor('wf-1', 'exec-1');
        $executor->execute(
            static function (WorkflowContext $ctx): void {
                $ctx->callActivity('Charge');
                $ctx->callActivity('Ship');
                $ctx->callActivity('Notify');
                $ctx->callActivity('Audit');
            },
            null,
            $history,
        );

        $derived = new OrchestrationExecutor('wf-1', 'exec-1')->execute(static function (WorkflowContext $ctx): void {
            $ctx->callActivity('Charge');
            $ctx->callActivity('Ship');
            $ctx->callActivity('Notify');
            $ctx->callActivity('Audit');
        }, null)->actions;

        $this->assertSame('recorded-by-daprd', $executor->taskExecutionId(1));
        // Only an empty string is absent: a recorded "0" is a value and must be kept.
        $this->assertSame('0', $executor->taskExecutionId(4));
        $this->assertNotSame($derived[1]->taskExecutionId, $executor->taskExecutionId(1));
        // A missing or empty recorded value counts as absent, so the derived value takes over.
        $this->assertSame($derived[2]->taskExecutionId, $executor->taskExecutionId(2));
        $this->assertSame($derived[3]->taskExecutionId, $executor->taskExecutionId(3));
    }

    public function testHistoryTaskScheduledCarriesTheTaskExecutionIdIntoTheHistoryEvent(): void
    {
        $event = new Proto\HistoryEvent()
            ->setEventId(2)
            ->setTaskScheduled(
                new Proto\TaskScheduledEvent()
                    ->setName('Charge')
                    ->setTaskExecutionId('0b1c2d3e-0000-4000-8000-000000000001'),
            );

        $converted = HistoryEventMapper::map($event);

        $this->assertEquals(
            new History\TaskScheduled(2, 'Charge', '0b1c2d3e-0000-4000-8000-000000000001'),
            $converted->data,
        );
    }

    public function testWorkerSendsTheDerivedIdOnTheScheduleTaskAction(): void
    {
        $registry = $this->chargeWorkflowRegistry();

        $first = $this->scheduledTaskExecutionId($registry, executionId: 'exec-1');
        $again = $this->scheduledTaskExecutionId($registry, executionId: 'exec-1');
        $nextGeneration = $this->scheduledTaskExecutionId($registry, executionId: 'exec-2');

        $this->assertMatchesRegularExpression(self::UUID_PATTERN, $first);
        $this->assertSame($first, $again);
        // The request's execution ID reaches the executor, so a continue-as-new generation differs.
        $this->assertNotSame($first, $nextGeneration);
    }

    public function testWorkerHandsTheActivityRequestIdToTheActivityContext(): void
    {
        $registry = new Registry();
        $registry->addNamedActivity('Charge', static fn(ActivityContext $ctx): array => [
            $ctx->getTaskId(),
            $ctx->getTaskExecutionId(),
        ]);
        $worker = new TestableTaskHubGrpcWorker();

        $worker->processWorkItemForTest($this->activityWorkItem('0b1c2d3e-0000-4000-8000-000000000001'), $registry);
        $worker->processWorkItemForTest($this->activityWorkItem(''), $registry);

        $results = array_map(static fn(Proto\ActivityResponse $response): mixed => json_decode(
            $response->getResultUnwrapped(),
            true,
            flags: JSON_THROW_ON_ERROR,
        ), $worker->getActivityResponses());
        $this->assertSame(
            [
                [4, '0b1c2d3e-0000-4000-8000-000000000001'],
                [4, ''],
            ],
            $results,
        );
    }

    public function testActivityContextWithoutAnIdReturnsAnEmptyString(): void
    {
        $this->assertSame('', new ActivityContext('Charge', 'wf-1', 1)->getTaskExecutionId());
        $this->assertSame('', new ActivityContext('Charge', 'wf-1', 1, ['a' => 1])->getTaskExecutionId());
        $this->assertSame('abc', new ActivityContext('Charge', 'wf-1', 1, null, 'abc')->getTaskExecutionId());
    }

    /**
     * @return array<int, Action\ScheduleTask> The actions of the first turn, keyed by sequence ID
     */
    private function scheduleTwoActivities(string $instanceId, string $executionId): array
    {
        return new OrchestrationExecutor($instanceId, $executionId)->execute(
            static function (WorkflowContext $ctx): void {
                $ctx->callActivity('Reserve');
                $ctx->callActivity('Charge');
            },
            null,
        )->actions;
    }

    private function chargeWorkflowRegistry(): Registry
    {
        $registry = new Registry();
        $registry->addNamedOrchestrator('Checkout', static function (WorkflowContext $ctx) {
            yield $ctx->callActivity('Charge');
        });

        return $registry;
    }

    private function scheduledTaskExecutionId(Registry $registry, string $executionId): string
    {
        $worker = new TestableTaskHubGrpcWorker();
        $request = new Proto\WorkflowRequest()
            ->setInstanceId('checkout-1')
            ->setExecutionIdUnwrapped($executionId)
            ->setNewEvents([
                new Proto\HistoryEvent()->setExecutionStarted(new Proto\ExecutionStartedEvent()->setName('Checkout')),
            ]);

        $worker->processWorkItemForTest(
            new Proto\WorkItem()
                ->setWorkflowRequest($request)
                ->setCompletionToken('token'),
            $registry,
        );

        $actions = $worker->getWorkflowResponses()[0]->getActions();
        $this->assertCount(1, $actions);
        $this->assertTrue($actions[0]->hasScheduleTask());

        return $actions[0]->getScheduleTask()->getTaskExecutionId();
    }

    private function activityWorkItem(string $taskExecutionId): Proto\WorkItem
    {
        $request = new Proto\ActivityRequest()
            ->setName('Charge')
            ->setTaskId(4)
            ->setTaskExecutionId($taskExecutionId)
            ->setWorkflowInstance(new Proto\WorkflowInstance()->setInstanceId('checkout-1'));

        return new Proto\WorkItem()
            ->setActivityRequest($request)
            ->setCompletionToken('token');
    }
}
