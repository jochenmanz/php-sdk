<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Dapr\Grpc\Internal\Codec;
use Dapr\Testing\WorkflowTester;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\HistoryPropagation;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkflowActionMapper;
use Dapr\Workflow\PropagatedHistory;
use Dapr\Workflow\Registry;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\WorkflowContext;
use Generator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * A workflow that shares its history with the activities and child workflows it calls.
 */
class HistoryPropagationTest extends TestCase
{
    public function testAnActivityReadsTheResultsOfItsWorkflow(): void
    {
        $seen = self::shared(static function (WorkflowContext $ctx): Generator {
            yield $ctx->callActivity('Validate', ['id' => 7]);
            yield $ctx->callActivity('Read', propagateHistory: HistoryPropagation::OwnHistory);
        });

        self::assertSame(['Order'], array_column($seen, 'workflowName'));
        self::assertSame('order-1', $seen[0]->instanceId);
        self::assertSame(['valid' => true], $seen[0]->completionOf('Validate')?->getResult());
        self::assertNull($seen[0]->completionOf('Read'), 'the call that shared the history has not ended');
        self::assertNull($seen[0]->completionOf('Unknown'));
    }

    public function testNothingIsSharedUnlessTheWorkflowSaysSo(): void
    {
        self::assertSame([], self::shared(static fn(WorkflowContext $ctx) => yield $ctx->callActivity('Read')));
    }

    public function testLineageIncludesTheCallersOfTheWorkflow(): void
    {
        $names = static fn(HistoryPropagation $scope): array => array_column(self::shared(
            static function (WorkflowContext $ctx) use ($scope): Generator {
                yield $ctx->callActivity('Validate');
                yield $ctx->callChildWorkflow('Payment', $scope->name, propagateHistory: HistoryPropagation::OwnHistory);
            },
        ), 'workflowName');

        self::assertSame(['Order', 'Payment'], $names(HistoryPropagation::Lineage));
        self::assertSame(['Payment'], $names(HistoryPropagation::OwnHistory));
    }

    public function testAChildWorkflowDecidesByTheHistoryOfItsParent(): void
    {
        $registry = self::registry()->workflow('Ship', static function (WorkflowContext $ctx): Generator {
            yield $ctx->createTimer(1); // the history is there on every turn
            [$order] = $ctx->getPropagatedHistory();

            return $order->completionOf('Validate')?->getResult()['valid'] ?? false;
        });
        $registry->workflow('Order', static function (WorkflowContext $ctx): Generator {
            yield $ctx->callActivity('Validate');

            return yield $ctx->callChildWorkflow('Ship', propagateHistory: HistoryPropagation::OwnHistory);
        });

        self::assertTrue(new WorkflowTester($registry)->start('Order')->finish()->output());
    }

    /**
     * @param list<string> $expected
     */
    #[TestWith([HistoryPropagation::Lineage, ['Order', 'Loop']])]
    #[TestWith([HistoryPropagation::OwnHistory, ['Loop']])]
    public function testAWorkflowThatContinuesAsNewSeesItsPreviousRun(HistoryPropagation $scope, array $expected): void
    {
        $registry = self::registry()->workflow('Loop', static function (WorkflowContext $ctx, int $left): array {
            if ($left > 0) {
                $ctx->continueAsNew($left - 1);
            }

            return array_column($ctx->getPropagatedHistory(), 'workflowName');
        });
        $registry->workflow('Order', static fn(WorkflowContext $ctx) => yield $ctx->callChildWorkflow(
            'Loop',
            1,
            propagateHistory: $scope,
        ));

        self::assertSame($expected, new WorkflowTester($registry)->start('Order')->finish()->output());
    }

    public function testTheStepsOfTheCallerHaveTheirInputsTimesAndResults(): void
    {
        $now = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        [$order] = self::shared(static function (WorkflowContext $ctx): Generator {
            yield $ctx->callChildWorkflow('Double', 21);
            yield $ctx->callActivity('Read', propagateHistory: HistoryPropagation::OwnHistory);
        }, $now);

        self::assertSame(42, $order->completionOf('Double')?->getResult());
        $call = array_find($order->events, static fn($event): bool => $event->type === 'childWorkflowInstanceCreated');
        self::assertSame(21, $call?->getInput());
        foreach ($order->events as $event) {
            self::assertEquals($now, $event->timestamp, $event->type);
        }
        self::assertNotSame('', $order->appId);
    }

    public function testAWorkflowThatDoesNotReadABrokenHistoryRuns(): void
    {
        $codec = new Codec();
        $run = static function (\Closure $workflow) use ($codec): int {
            $result = new LocalExecutor(new Registry()->workflow('W', $workflow), new NullLogger())->execute($codec->encode(
                'WorkItem',
                ['workflowRequest' => [
                    'instanceId' => 'w',
                    'newEvents' => [['executionStarted' => ['name' => 'W']]],
                    'propagatedHistory' => ['chunks' => [['appId' => 'shop', 'rawEvents' => ["\xff"]]]],
                ]],
            ));

            return $codec->decode('WorkflowResponse', (string) $result?->message)['actions'][0]['completeWorkflow']['workflowStatus'];
        };

        self::assertSame(WorkflowActionMapper::COMPLETED, $run(static fn(): string => 'done'));
        self::assertSame(WorkflowActionMapper::FAILED, $run(static fn(WorkflowContext $ctx) => $ctx->getPropagatedHistory()));
    }

    public function testOnlyTheLastCallCounts(): void
    {
        [$order] = self::shared(static function (WorkflowContext $ctx): Generator {
            yield $ctx->callActivity('Validate');
            try {
                yield $ctx->callActivity('Validate', 'invalid');
            } catch (\Dapr\Workflow\TaskFailedException) {
                yield $ctx->callActivity('Read', propagateHistory: HistoryPropagation::OwnHistory);
            }
        });

        self::assertNull($order->completionOf('Validate'));
    }

    public function testEveryAttemptGetsTheHistory(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): Generator {
            $policy = new RetryPolicy(2, 1);
            yield $ctx->callActivity('A', retryPolicy: $policy, propagateHistory: HistoryPropagation::Lineage);
            yield $ctx->callChildWorkflow('C', retryPolicy: $policy, propagateHistory: HistoryPropagation::OwnHistory);
        });
        $scopes = [];
        foreach ([
            [],
            [ReplayHarness::failed(1)],
            [ReplayHarness::timerFired(2)],
            [ReplayHarness::completed(3)],
            [ReplayHarness::childFailed(4)],
            [ReplayHarness::timerFired(5)],
        ] as $events) {
            foreach ($h->turn($events)->actions as $action) {
                if ($action instanceof ScheduleTask || $action instanceof CreateChildWorkflow) {
                    $scopes[] = [$action->name, $action->propagation];
                }
            }
        }

        self::assertSame([
            ['A', HistoryPropagation::Lineage],
            ['A', HistoryPropagation::Lineage],
            ['C', HistoryPropagation::OwnHistory],
            ['C', HistoryPropagation::OwnHistory],
        ], $scopes);
        $h->assertReplayStable();
    }

    /**
     * @return list<PropagatedHistory> what the activity `Read` has received when the workflow `Order` ran
     */
    private static function shared(\Closure $order, \DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        $seen = null;
        $registry = self::registry()
            ->workflow('Order', $order)
            ->activity('Read', static function (ActivityContext $ctx) use (&$seen): void {
                $seen = $ctx->getPropagatedHistory();
            });
        new WorkflowTester($registry, $now)->start('Order', instanceId: 'order-1')->finish();
        self::assertNotNull($seen);

        return $seen;
    }

    private static function registry(): Registry
    {
        return new Registry()
            ->activity('Validate', static fn(ActivityContext $ctx, mixed $input): array => $input === 'invalid'
                ? throw new RuntimeException('invalid')
                : ['valid' => true])
            ->workflow('Double', static fn(WorkflowContext $ctx, int $number): int => $number * 2)
            ->workflow('Payment', static fn(WorkflowContext $ctx, string $scope) => yield $ctx->callActivity(
                'Read',
                propagateHistory: constant(HistoryPropagation::class . "::{$scope}"),
            ));
    }
}
