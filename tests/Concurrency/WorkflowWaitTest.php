<?php

declare(strict_types=1);

use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Exceptions\WaitTimedOut;
use Dapr\Mocks\VirtualSidecar;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use PHPUnit\Framework\TestCase;

final class WorkflowWaitTest extends TestCase
{
    private int $polls = 0;

    public function testWaitingForCompletionPollsWithoutHoldingUpASibling(): void
    {
        $sidecar = $this->sidecar(completesAfterPolls: 3);
        $started = hrtime(true);
        $siblingDoneAt = null;

        $results = Concurrent::all(
            static fn() => new WorkflowHandler($sidecar)->waitForWorkflowCompletion('wf', 10.0, 60),
            static function () use ($sidecar, $started, &$siblingDoneAt): string {
                new StateHandler($sidecar)->get('s', 'quick');
                $siblingDoneAt = (hrtime(true) - $started) / 1e9;

                return 'done';
            },
        );

        self::assertSame(WorkflowStatus::Completed, $results[0]->runtimeStatus);
        self::assertSame(3, $this->polls);
        self::assertLessThan(0.05, $siblingDoneAt, 'Sibling should not wait for workflow polling');
    }

    public function testAFailureElsewhereCancelsAWaitThatWouldRunForMinutes(): void
    {
        $sidecar = $this->sidecar(completesAfterPolls: 1_000_000, failing: ['bad']);
        $started = hrtime(true);
        $cancelled = false;

        try {
            Concurrent::all(
                static function () use ($sidecar, &$cancelled): void {
                    try {
                        new WorkflowHandler($sidecar)->waitForWorkflowCompletion('wf', 300.0, 20_000);
                    } catch (TaskCancelled $thrown) {
                        $cancelled = true;

                        throw $thrown;
                    }
                },
                static fn() => new StateHandler($sidecar)->get('s', 'bad'),
            );
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertTrue($cancelled);
        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9, '300 s wait should not hold the group open');
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    public function testTheTimeoutStillApplies(): void
    {
        $sidecar = $this->sidecar(completesAfterPolls: 1_000_000);

        $this->expectException(WaitTimedOut::class);
        new WorkflowHandler($sidecar)->waitForWorkflowCompletion('wf', 0.1, 20);
    }

    public function testAStateWithoutATimestampIsRefusedNotReadAsTheEpoch(): void
    {
        $sidecar = new VirtualSidecar(answers: static fn(string $path): ?array => (
            str_ends_with($path, '/workflows/dapr/wf')
                ? [200, '{"instanceID":"wf","runtimeStatus":"RUNNING","lastUpdatedAt":"2025-01-01T00:00:00Z"}']
                : null
        ));
        Scheduler::get()->attach($sidecar);

        try {
            new WorkflowHandler($sidecar)->getWorkflowState('wf');
            self::fail('Missing timestamp must not default to Unix epoch');
        } catch (DaprException $failure) {
            self::assertStringContainsString('createdAt', $failure->getMessage());
            self::assertStringContainsString("'wf'", $failure->getMessage());
        }
    }

    public function testThePollsGoThroughThePublicGetWorkflowStateSoAnOverrideTakesEffect(): void
    {
        $sidecar = $this->sidecar(completesAfterPolls: 2);
        $handler = new class($sidecar) extends WorkflowHandler {
            /** @var list<string> */
            public array $reads = [];

            #[\Override]
            public function getWorkflowState(string $instanceId): WorkflowState
            {
                $this->reads[] = $instanceId;

                return parent::getWorkflowState($instanceId);
            }
        };

        $state = $handler->waitForWorkflowCompletion('wf', 10.0, 1);

        self::assertSame(WorkflowStatus::Completed, $state->runtimeStatus);
        self::assertSame(['wf', 'wf'], $handler->reads);
    }

    private function sidecar(int $completesAfterPolls, array $failing = []): VirtualSidecar
    {
        $sidecar = new VirtualSidecar(['quick' => 2], $failing, answers: function (string $path) use (
            $completesAfterPolls,
        ): ?array {
            if (!str_ends_with($path, '/workflows/dapr/wf')) {
                return null;
            }
            ++$this->polls;
            $status = $this->polls >= $completesAfterPolls ? 'COMPLETED' : 'RUNNING';

            return [
                200,
                '{"instanceID":"wf","runtimeStatus":"'
                    . $status
                    . '","createdAt":"2025-01-01T00:00:00Z","lastUpdatedAt":"2025-01-01T00:00:00Z"}',
            ];
        });
        Scheduler::get()->attach($sidecar);

        return $sidecar;
    }
}
