<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Closure;
use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Exceptions\WaitTimedOut;
use Dapr\Tests\Mocks\MockTransport;
use Dapr\Tests\Mocks\VirtualSidecar;
use Dapr\Workflow\WorkflowState;
use Dapr\Workflow\WorkflowStatus;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkflowHandlerTest extends TestCase
{
    public function testTheStateOfAnInstanceIsRead(): void
    {
        self::assertEquals(
            new WorkflowState(
                'wf-1',
                'Order',
                WorkflowStatus::Running,
                new DateTimeImmutable('2026-01-01T00:00:00Z'),
                new DateTimeImmutable('2026-01-01T00:00:01Z'),
                ['key' => 'value'],
            ),
            self::dapr(self::state('RUNNING', ['key' => 'value']))->workflow->getState('wf-1'),
        );
    }

    public function testTheStatusTellsWhetherTheInstanceHasEnded(): void
    {
        $statuses = [
            'PENDING' => false,
            'RUNNING' => false,
            'SUSPENDED' => false,
            'CONTINUED_AS_NEW' => false,
            'STALLED' => false,
            'COMPLETED' => true,
            'FAILED' => true,
            'CANCELED' => true,
            'TERMINATED' => true,
        ];
        foreach ($statuses as $status => $hasEnded) {
            $read = self::dapr(self::state($status))->workflow->getState('wf-1')->runtimeStatus;
            self::assertSame([$status, $hasEnded], [$read->value, $read->isTerminal()]);
        }
        $unnamed = self::dapr(self::state('UNKNOWN'))->workflow->getState('wf-1')->runtimeStatus;
        self::assertSame(WorkflowStatus::Stalled, $unnamed, 'Dapr 1.19 has no name for STALLED');

        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('HIBERNATING');
        self::dapr(self::state('HIBERNATING'))->workflow->getState('wf-1');
    }

    public function testAnEndedInstanceTellsItsResultOrItsFailure(): void
    {
        $workflow = self::dapr(
            self::state('COMPLETED', ['dapr.workflow.output' => '{"total":42}', 'dapr.workflow.input' => '"in"']),
            self::state('FAILED', [
                'dapr.workflow.failure.error_type' => 'TaskFailedException',
                'dapr.workflow.failure.error_message' => 'card declined',
            ]),
            self::state('COMPLETED', ['dapr.workflow.output' => 'not json']),
        )->workflow;

        $completed = $workflow->getState('wf-1');
        self::assertSame([['total' => 42], 'in', null], [$completed->getOutput(), $completed->getInput(), $completed->getFailureMessage()]);
        $failed = $workflow->getState('wf-1');
        self::assertSame([null, 'TaskFailedException: card declined'], [$failed->getOutput(), $failed->getFailureMessage()]);
        $unreadable = $workflow->getState('wf-1');
        $this->expectException(MalformedResponse::class);
        $unreadable->getOutput();
    }

    /** @return iterable<string, array{Closure(DaprClient): WorkflowState, WorkflowStatus, int}> */
    public static function waits(): iterable
    {
        yield 'start' => [static fn(DaprClient $dapr) => $dapr->workflow->waitForStart('wf', pollIntervalMs: 10), WorkflowStatus::Running, 2];
        yield 'completion' => [static fn(DaprClient $dapr) => $dapr->workflow->waitForCompletion('wf', INF, 10), WorkflowStatus::Completed, 3];
    }

    /** @param Closure(DaprClient): WorkflowState $wait */
    #[DataProvider('waits')]
    public function testAWaitPollsUntilItsGoalWithoutHoldingUpSiblings(Closure $wait, WorkflowStatus $reached, int $polls): void
    {
        $statuses = ['PENDING', 'RUNNING', 'COMPLETED'];
        $events = [];
        $sidecar = new VirtualSidecar(['quick' => 2], answers: static function (string $path) use ($statuses, &$events): ?array {
            if (!str_ends_with($path, '/workflows/dapr/wf')) {
                return null;
            }
            $events[] = 'poll';

            return [200, self::state($statuses[count(array_keys($events, 'poll', true)) - 1])];
        });
        Scheduler::get()->attach($sidecar);
        $dapr = DaprClient::over($sidecar);

        [$state] = Concurrent::all(static fn() => $wait($dapr), static function () use ($dapr, &$events): void {
            $dapr->state->get('s', 'quick');
            $events[] = 'sibling';
        });

        self::assertSame($reached, $state->runtimeStatus);
        self::assertSame(['poll', 'sibling', ...array_fill(0, $polls - 1, 'poll')], $events);
    }

    public function testAWaitEndsAtItsTimeoutAndNotAfterItsPollInterval(): void
    {
        $workflow = self::dapr(self::state('RUNNING'), self::state('RUNNING'))->workflow;
        $started = hrtime(true);

        try {
            $workflow->waitForCompletion('wf-1', timeoutSeconds: 0.01, pollIntervalMs: 20_000);
            self::fail('The instance never completed');
        } catch (WaitTimedOut $timeout) {
            self::assertStringContainsString("Workflow 'wf-1' did not complete within 0.01s; it is RUNNING", $timeout->getMessage());
        }

        self::assertLessThan(10, (hrtime(true) - $started) / 1e9);
        $this->expectException(InvalidArgumentException::class);
        $workflow->waitForStart('wf-1', timeoutSeconds: NAN);
    }

    public function testAFailureElsewhereCancelsAWaitDuringItsPause(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 3], ['bad']);
        Scheduler::get()->attach($sidecar);
        $dapr = DaprClient::over($sidecar);
        $started = hrtime(true);
        $isCancelled = false;

        try {
            Concurrent::all(static function () use ($dapr, &$isCancelled): void {
                try {
                    $dapr->workflow->waitForCompletion('wf', 300.0, 20_000);
                } catch (TaskCancelled $cancelled) {
                    $isCancelled = true;

                    throw $cancelled;
                }
            }, static fn() => $dapr->state->get('s', 'bad'));
            self::fail('Expected the failure of the sibling');
        } catch (DaprException) {
        }

        self::assertTrue($isCancelled);
        self::assertLessThan(10, (hrtime(true) - $started) / 1e9);
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    private static function dapr(string ...$answers): DaprClient
    {
        return DaprClient::over(new MockTransport(array_map(static fn(string $answer): Response => new Response(200, [], $answer), array_values($answers))));
    }

    /** @param array<string, string> $properties */
    private static function state(string $status, array $properties = []): string
    {
        return json_encode([
            'instanceID' => 'wf-1',
            'workflowName' => 'Order',
            'runtimeStatus' => $status,
            'createdAt' => '2026-01-01T00:00:00Z',
            'lastUpdatedAt' => '2026-01-01T00:00:01Z',
            'properties' => (object) $properties,
        ]);
    }
}
