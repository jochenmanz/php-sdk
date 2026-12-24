<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Tests\Mocks\ArrayHistoryExecutor;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\WorkflowContext;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Activities use the task execution ID as an idempotency key, so a wrong one charges a customer twice, or never.
 */
final class WorkflowTaskExecutionIdTest extends TestCase
{
    /**
     * An activity may run again after an update of the SDK, which must not derive other IDs then.
     */
    public function testARunningInstanceKeepsItsIdsWhenTheSdkIsUpdated(): void
    {
        self::assertSame(
            ['17b2cf56-114f-82c2-b122-bef554d33055', '8b895192-5880-8293-873e-5ef506fe92bf'],
            self::ids('wf-1', 'exec-1'),
        );
    }

    public function testTwoCallsNeverShareAnId(): void
    {
        $ids = [
            ...self::ids('wf-1', 'exec-1'),
            ...self::ids('wf-1', 'exec-2'), // after continue-as-new
            ...self::ids('wf-2', 'exec-1'),
            ...self::ids('wf-1e', 'xec-1'),
            ...self::ids('wf-1', ''),
        ];

        self::assertCount(10, array_unique($ids));
    }

    /**
     * The first attempt has run with the ID in the history, whatever this SDK would derive.
     */
    #[TestWith(['recorded-by-dapr', 'recorded-by-dapr'])]
    #[TestWith(['0', '0'])]
    #[TestWith(['', '17b2cf56-114f-82c2-b122-bef554d33055'])]
    public function testARetryHasTheIdThatHistoryRecorded(string $recorded, string $expected): void
    {
        $actions = new ArrayHistoryExecutor('wf-1', 'exec-1')->execute(
            static fn(WorkflowContext $ctx) => $ctx->callActivity('Charge', retryPolicy: new RetryPolicy(3, 1))->await(),
            null,
            [
                ['type' => 'taskScheduled', 'taskId' => 1, 'name' => 'Charge', 'taskExecutionId' => $recorded],
                ReplayHarness::failed(1),
                ['type' => 'timerCreated', 'taskId' => 2],
                ReplayHarness::timerFired(2),
            ],
        )->actions;

        self::assertSame($expected, $actions[3]->taskExecutionId);
    }

    /**
     * @return list<string> of the first two calls
     */
    private static function ids(string $instanceId, string $executionId): array
    {
        $actions = new ArrayHistoryExecutor($instanceId, $executionId)->execute(static function (WorkflowContext $ctx): void {
            $ctx->callActivity('Reserve');
            $ctx->callActivity('Charge');
        }, null)->actions;

        return [$actions[1]->taskExecutionId, $actions[2]->taskExecutionId];
    }
}
