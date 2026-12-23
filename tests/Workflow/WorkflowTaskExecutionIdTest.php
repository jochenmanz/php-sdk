<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Internal\History\HistoryEventMapper;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\Registry;
use Dapr\Workflow\Internal\Action;
use Dapr\Workflow\WorkflowContext;
use PHPUnit\Framework\TestCase;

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
        $result = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('wf-1')->execute(static function (WorkflowContext $ctx): void {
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
        $executor = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('wf-1', 'exec-1');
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

        $derived = new \Dapr\Tests\Mocks\ArrayHistoryExecutor('wf-1', 'exec-1')->execute(static function (WorkflowContext $ctx): void {
            $ctx->callActivity('Charge');
            $ctx->callActivity('Ship');
            $ctx->callActivity('Notify');
            $ctx->callActivity('Audit');
        }, null)->actions;

        $this->assertSame('recorded-by-daprd', $executor->replay->ids->taskExecutionId(1));
        // Only an empty string is absent: a recorded "0" is a value and must be kept.
        $this->assertSame('0', $executor->replay->ids->taskExecutionId(4));
        $this->assertNotSame($derived[1]->taskExecutionId, $executor->replay->ids->taskExecutionId(1));
        // A missing or empty recorded value counts as absent, so the derived value takes over.
        $this->assertSame($derived[2]->taskExecutionId, $executor->replay->ids->taskExecutionId(2));
        $this->assertSame($derived[3]->taskExecutionId, $executor->replay->ids->taskExecutionId(3));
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
        return new \Dapr\Tests\Mocks\ArrayHistoryExecutor($instanceId, $executionId)->execute(
            static function (WorkflowContext $ctx): void {
                $ctx->callActivity('Reserve');
                $ctx->callActivity('Charge');
            },
            null,
        )->actions;
    }

    /**
     * Activities use the ID as an idempotency key. If a new release of the SDK derived other IDs, an activity that runs
     * again after the update could charge a customer twice.
     */
    public function testARunningInstanceKeepsItsIdsWhenTheSdkIsUpdated(): void
    {
        $actions = $this->scheduleTwoActivities('wf-1', 'exec-1');

        $this->assertSame('17b2cf56-114f-82c2-b122-bef554d33055', $actions[1]->taskExecutionId);
        $this->assertSame('8b895192-5880-8293-873e-5ef506fe92bf', $actions[2]->taskExecutionId);
    }
}
