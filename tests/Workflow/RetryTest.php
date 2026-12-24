<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Closure;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\NonDeterministicWorkflowException;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Retries of activities and child workflows. The harness dates its turns in January 2026, one minute apart, so a decision by
 * the real clock would give a wrong result.
 */
final class RetryTest extends TestCase
{
    public function testAnActivityKeepsItsExecutionIdOverAllAttempts(): void
    {
        $h = new ReplayHarness(self::charge(new RetryPolicy(5, 1, 2)));

        $started = $h->turn()->actions;
        $id = $started[1]->taskExecutionId;
        $attempt = new ScheduleTask('Charge', ['order' => 7], $id);
        self::assertEquals([1 => $attempt], $started);

        self::assertEquals([2 => self::activityTimer('00:01:01', $id)], $h->turn([ReplayHarness::failed(1)])->actions);
        self::assertEquals([3 => $attempt], $h->turn([ReplayHarness::timerFired(2)])->actions);
        self::assertEquals([4 => self::activityTimer('00:03:02', $id)], $h->turn([ReplayHarness::failed(3)])->actions);
        self::assertEquals([5 => $attempt], $h->turn([ReplayHarness::timerFired(4)])->actions);
        self::assertEquals([6 => new CompleteOrchestration('charged')], $h->turn([ReplayHarness::completed(5, 'charged')])->actions);
        $h->assertReplayStable();
    }

    /**
     * @return iterable<string, array{string, string|null, array{string, string, string}}> execution ID, instance ID that the
     *     workflow chooses, and the instance IDs of three attempts
     */
    public static function childInstances(): iterable
    {
        $derived = static fn(string $separator, int $task): string => 'child-' . substr(hash('sha256', "replay-1{$separator}{$task}"), 0, 32);
        $ofRun = static fn(string $run): array => array_map(static fn(int $task): string => $derived("\0{$run}\0", $task), [1, 3, 5]);

        yield 'first run' => ['run-1', null, $ofRun('run-1')];
        yield 'after continue-as-new' => ['run-2', null, $ofRun('run-2')];
        yield 'without an execution ID' => ['', null, array_map(static fn(int $task): string => $derived('-', $task), [1, 3, 5])];
        yield 'chosen by the workflow' => ['run-1', 'fulfil-7', ['fulfil-7', 'fulfil-7', 'fulfil-7']];
    }

    /**
     * Dapr refuses an instance ID that it knows already, and links the attempts by the ID of the first one.
     *
     * @param array{string, string, string} $instances
     */
    #[DataProvider('childInstances')]
    public function testEveryAttemptOfAChildWorkflowNamesTheFirstOne(string $run, ?string $chosen, array $instances): void
    {
        [$first, $second, $third] = $instances;
        $h = new ReplayHarness(static fn(WorkflowContext $ctx) => $ctx->callChildWorkflow(
            'Fulfil',
            ['order' => 7],
            instanceId: $chosen,
            retryPolicy: new RetryPolicy(5, 1),
        )->await(), executionId: $run);
        $child = static fn(string $id, ?string $parent = null) => new CreateChildWorkflow($id, 'Fulfil', ['order' => 7], retryParentInstanceId: $parent);

        self::assertEquals([1 => $child($first)], $h->turn()->actions);
        self::assertEquals([2 => self::childTimer('00:01:01', $first)], $h->turn([ReplayHarness::childFailed(1)])->actions);
        self::assertEquals([3 => $child($second, $first)], $h->turn([ReplayHarness::timerFired(2)])->actions);
        self::assertEquals([4 => self::childTimer('00:03:01', $first)], $h->turn([ReplayHarness::childFailed(3)])->actions);
        self::assertEquals([5 => $child($third, $first)], $h->turn([ReplayHarness::timerFired(4)])->actions);
        self::assertEquals([6 => new CompleteOrchestration('sent')], $h->turn([ReplayHarness::childCompleted(5, 'sent')])->actions);
        $h->assertReplayStable();
    }

    /** @return iterable<string, array{RetryPolicy, list<array{0: string, 1: array<string, mixed>}>}> policy, and the failures */
    public static function finalFailures(): iterable
    {
        yield 'no attempts left' => [new RetryPolicy(2, 1), [['First', []], ['Last', []]]];
        yield 'one attempt, so nobody asks the predicate' => [
            new RetryPolicy(1, 1, handle: static fn(): bool => throw new LogicException('asked')),
            [['Last', []]],
        ];
        yield 'predicate refuses' => [
            new RetryPolicy(5, 1, handle: static fn(TaskFailedException $e): bool => [$e->taskName, $e->errorType] === ['Charge', 'First']),
            [['First', []], ['Last', []]],
        ];
        yield 'non-retriable, whatever the predicate says' => [
            new RetryPolicy(5, 1, handle: static fn(): bool => true),
            [['Last', ['isNonRetriable' => true]]],
        ];
        yield 'replay mismatch in the called workflow' => [new RetryPolicy(5, 1), [[NonDeterministicWorkflowException::class, []]]];
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>}> $failures
     */
    #[DataProvider('finalFailures')]
    public function testTheWorkflowGetsTheFailureThatEndsTheRetries(RetryPolicy $policy, array $failures): void
    {
        foreach (['activity', 'childWorkflow'] as $kind) {
            $h = new ReplayHarness(self::charge($policy, $kind));
            $h->turn();
            foreach ($failures as $i => [$type, $details]) {
                $task = (2 * $i) + 1;
                if ($i > 0) {
                    $h->turn([ReplayHarness::timerFired($task - 1)]);
                }
                $turn = $h->turn([$kind === 'activity'
                    ? ReplayHarness::failed($task, $type, 'why', $details)
                    : ReplayHarness::childFailed($task, $type, 'why', $details)]);
            }

            self::assertEquals([$task + 1 => new CompleteOrchestration('gave up')], $turn->actions, $kind);
            self::assertSame([[$kind, 'Charge', $type, 'why']], $h->observed());
            $h->assertReplayStable();
        }
    }

    public function testTheRetryTimeoutRunsFromTheCallInTheTimeOfTheWorkflow(): void
    {
        $workflow = static function (WorkflowContext $ctx): string {
            $ctx->createTimer(300)->await();
            try {
                return $ctx->callActivity('Charge', retryPolicy: new RetryPolicy(5, 1, retryTimeout: 60))->await();
            } catch (TaskFailedException) {
                return 'gave up';
            }
        };
        $failedAt = static function (string $time) use ($workflow): array {
            $h = new ReplayHarness($workflow);
            $h->turn();
            $h->turn([ReplayHarness::timerFired(1)], at: '2026-01-01T00:05:00Z');
            $actions = $h->turn([ReplayHarness::failed(2)], at: "2026-01-01T{$time}Z")->actions;
            $h->assertReplayStable();

            return $actions;
        };

        self::assertEquals(new DateTimeImmutable('2026-01-01T00:06:01Z'), $failedAt('00:06:00')[3]->fireAt);
        self::assertEquals([3 => new CompleteOrchestration('gave up')], $failedAt('00:06:00.001'));
    }

    public function testDelaysGrowUpToTheirLimitAndRunFromTheFailure(): void
    {
        $h = new ReplayHarness(self::charge(new RetryPolicy(6, 1, 2, 5)));
        $h->turn();

        $timers = [
            '00:10:00.000' => '00:10:01.000',
            '00:20:00.500' => '00:20:02.500',
            '00:30:00.000' => '00:30:04.000',
            '00:40:00.250' => '00:40:05.250',
            '00:50:00.000' => '00:50:05.000',
        ];
        $task = 1;
        foreach ($timers as $failedAt => $fireAt) {
            $timer = $h->turn([ReplayHarness::failed($task)], at: "2026-01-01T{$failedAt}Z")->actions[$task + 1];
            self::assertSame($fireAt, $timer->fireAt->format('H:i:s.v'));
            // It fires late, which must not move the next one.
            $h->turn([ReplayHarness::timerFired($task + 1)], at: new DateTimeImmutable("2026-01-01T{$failedAt}Z")->modify('+5 minutes')->format('c'));
            $task += 2;
        }
        $h->assertReplayStable();
    }

    public function testADelayBeyondTheLastTimeOfDaprEndsTheRetries(): void
    {
        $afterFailureAtTheEnd = static function (float $delay): array {
            $h = new ReplayHarness(self::charge(new RetryPolicy(3, $delay)));
            $h->turn();

            return $h->turn([ReplayHarness::failed(1)], at: '9999-12-31T23:59:58.500Z')->actions;
        };
        self::assertEquals(new DateTimeImmutable('9999-12-31T23:59:59.500Z'), $afterFailureAtTheEnd(1)[2]->fireAt);
        self::assertEquals([2 => new CompleteOrchestration('gave up')], $afterFailureAtTheEnd(1.5));

        $h = new ReplayHarness(self::charge(new RetryPolicy(3, 1, 1e100)));
        $h->turn();
        $h->turn([ReplayHarness::failed(1)]);
        $h->turn([ReplayHarness::timerFired(2)]);
        self::assertEquals([4 => new CompleteOrchestration('gave up')], $h->turn([ReplayHarness::failed(3)])->actions);
        $h->assertReplayStable();
    }

    /**
     * Not in the order of the calls, which would give the timers other sequence IDs than the history has.
     */
    public function testParallelRetriesGoOnInTheOrderOfTheHistory(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): array {
            $policy = new RetryPolicy(3, 1);
            $child = $ctx->callChildWorkflow('Fulfil', retryPolicy: $policy);
            $charge = $ctx->callActivity('Charge', retryPolicy: $policy);

            return $ctx->whenAll(['child' => $child, 'charge' => $charge])->await();
        });
        $started = $h->turn()->actions;

        self::assertEquals([
            3 => self::activityTimer('00:01:01', $started[2]->taskExecutionId),
            4 => self::childTimer('00:01:01', $started[1]->instanceId),
        ], $h->turn([ReplayHarness::failed(2), ReplayHarness::childFailed(1)])->actions);
        self::assertSame([5 => 'Fulfil'], self::names($h->turn([ReplayHarness::timerFired(4)])->actions));
        self::assertSame([6 => 'Charge'], self::names($h->turn([ReplayHarness::timerFired(3)])->actions));
        $done = $h->turn([ReplayHarness::completed(6, 'receipt'), ReplayHarness::childCompleted(5, 'sent')]);
        self::assertEquals([7 => new CompleteOrchestration(['child' => 'sent', 'charge' => 'receipt'])], $done->actions);
        $h->assertReplayStable();
    }

    public function testWhenAllFailsAtOnceWhileAnotherTaskRetries(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): string {
            $a = $ctx->callActivity('A', retryPolicy: new RetryPolicy(1, 1));
            $b = $ctx->callActivity('B', retryPolicy: new RetryPolicy(3, 1));
            try {
                $ctx->whenAll([$a, $b])->await();
            } catch (TaskFailedException $failure) {
                return $failure->taskName;
            }

            return 'no failure';
        });

        $h->turn();
        self::assertSame([3 => 'B-retry'], self::names($h->turn([ReplayHarness::failed(2)])->actions));
        self::assertEquals([4 => new CompleteOrchestration('A')], $h->turn([ReplayHarness::failed(1)])->actions);
        $h->assertReplayStable();
    }

    public function testARetryingTaskCanWinOrLoseARaceAndGoesOnWhenAwaited(): void
    {
        $workflow = static function (WorkflowContext $ctx): array {
            $a = $ctx->callActivity('A', retryPolicy: new RetryPolicy(3, 1));
            $deadline = $ctx->createTimer(600);
            if ($ctx->whenAny([$a, $deadline])->await() === $a) {
                return ['won', $a->getResult()];
            }
            $ctx->callActivity('Cleanup');

            return ['late', $a->await()];
        };

        $wins = new ReplayHarness($workflow);
        $wins->turn();
        $wins->turn([ReplayHarness::failed(1)]);
        self::assertSame([4 => 'A'], self::names($wins->turn([ReplayHarness::timerFired(3)])->actions));
        self::assertEquals([5 => new CompleteOrchestration(['won', 'ok'])], $wins->turn([ReplayHarness::completed(4, 'ok')])->actions);
        $wins->assertReplayStable();

        $loses = new ReplayHarness($workflow);
        $loses->turn();
        $loses->turn([ReplayHarness::failed(1)]);
        self::assertSame([4 => 'Cleanup'], self::names($loses->turn([ReplayHarness::timerFired(2)])->actions));
        self::assertSame([5 => 'A'], self::names($loses->turn([ReplayHarness::timerFired(3)])->actions));
        self::assertEquals([6 => new CompleteOrchestration(['late', 'ok'])], $loses->turn([ReplayHarness::completed(5, 'ok')])->actions);
        $loses->assertReplayStable();
    }

    public function testATaskThatNobodyAwaitsIsNotRetried(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): void {
            $ctx->callActivity('Charge', retryPolicy: new RetryPolicy(5, 1));
            $ctx->createTimer(60)->await();
        });

        $h->turn();
        self::assertSame([], $h->turn([ReplayHarness::failed(1)])->actions);
        self::assertSame([3], array_keys($h->turn([ReplayHarness::timerFired(2)])->actions));
        $h->assertReplayStable();
    }

    public function testAPredicateThatThrowsFailsTheWorkflow(): void
    {
        $h = new ReplayHarness(self::charge(new RetryPolicy(3, 1, handle: static fn(): bool => throw new LogicException('impure predicate'))));
        $h->turn();

        $this->expectExceptionObject(new LogicException('impure predicate'));
        $h->turn([ReplayHarness::failed(1)]);
    }

    /**
     * One call of "Charge", which records the failure that it ends with.
     *
     * @return Closure(WorkflowContext, mixed, ArrayObject): mixed
     */
    private static function charge(RetryPolicy $policy, string $kind = 'activity'): Closure
    {
        return static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen) use ($policy, $kind): mixed {
            try {
                return ($kind === 'activity'
                    ? $ctx->callActivity('Charge', ['order' => 7], retryPolicy: $policy)
                    : $ctx->callChildWorkflow('Charge', ['order' => 7], retryPolicy: $policy))->await();
            } catch (TaskFailedException $e) {
                $seen[] = [$e->taskKind->value, $e->taskName, $e->errorType, $e->errorMessage];

                return 'gave up';
            }
        };
    }

    private static function activityTimer(string $fireAt, string $executionId): CreateActivityRetryTimer
    {
        return new CreateActivityRetryTimer('Charge-retry', new DateTimeImmutable("2026-01-01T{$fireAt}Z"), $executionId);
    }

    private static function childTimer(string $fireAt, string $firstInstanceId): CreateChildWorkflowRetryTimer
    {
        return new CreateChildWorkflowRetryTimer('Fulfil-retry', new DateTimeImmutable("2026-01-01T{$fireAt}Z"), $firstInstanceId);
    }

    /**
     * @param array<int, object> $actions
     *
     * @return array<int, string> by sequence ID
     */
    private static function names(array $actions): array
    {
        return array_map(static fn(object $action): string => $action->name, $actions);
    }
}
