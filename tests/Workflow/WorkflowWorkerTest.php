<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemExecutor;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowWorker;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;

final class WorkflowWorkerTest extends WorkflowWorkerTestCase
{
    public function testTheWorkerServesItemsAndReportsTheirResults(): void
    {
        $registry = new Registry()->activity('Double', static fn($_, int $number): int => $number * 2);
        $sidecar = $this->sidecar([self::activity('Double', 1, '4'), self::activity('Double', 2, '5')]);

        $this->serve($registry, [$sidecar], stopAfter: 2);

        self::assertSame(['8', '10'], array_map(static fn(array $r): string => $r['result']['value'], $this->reported));
        self::assertSame([1, 2], array_column($this->reported, 'taskId'));
        $request = new Codec()->decode('GetWorkItemsRequest', $sidecar->messages[3][0]);
        self::assertSame(['capabilities' => [3, 2]], $request, 'health pings, and only new events for a known history');
    }

    public function testActivitiesProceedWhileOthersWait(): void
    {
        $log = [];
        $registry = new Registry()->activity('Wait', static function ($_, int $number) use (&$log): int {
            $log[] = "start {$number}";
            Concurrent::delay($number === 1 ? 0.05 : 0.0);
            $log[] = "end {$number}";

            return $number;
        });

        $this->serve($registry, [
            $this->sidecar([self::activity('Wait', 1, '1'), self::activity('Wait', 2, '2')]),
        ], stopAfter: 2, concurrency: 2);

        self::assertSame(['start 1', 'start 2', 'end 2', 'end 1'], $log);
    }

    public function testAStopLetsTheWorkInProgressFinish(): void
    {
        $registry = new Registry()->activity('Stop', function (): string {
            $this->loop?->stop();
            Concurrent::delay(0.05);

            return 'done';
        });

        $this->serve($registry, [$this->sidecar([self::activity('Stop', 1), self::activity('Stop', 2)])]);

        self::assertSame(['"done"'], array_map(static fn(array $r): string => $r['result']['value'], $this->reported));
    }

    /**
     * The sidecar ignores results for work whose stream has ended, causing that work to be redelivered.
     */
    public function testAStopKeepsTheStreamOpenUntilTheLastResultIsReported(): void
    {
        $registry = new Registry()->activity('Stop', function (): void {
            $this->loop?->stop();
            Concurrent::delay(0.05);
        });
        $endedBefore = null;
        $sidecar = new GrpcServer(static function (GrpcServer $server, int $stream, string $path) use (&$endedBefore): void {
            if ($path === self::GET_WORK_ITEMS) {
                $server->respond($stream, self::activity('Stop', 1));

                return;
            }
            if ($path !== self::HELLO) {
                $endedBefore = in_array(\Dapr\Grpc\Internal\Http2\Frame::RST_STREAM, array_column($server->control, 'type'), true);
            }
            self::answer($server, $stream);
        });

        $this->serve($registry, [$sidecar], concurrency: 2);

        self::assertFalse($endedBefore);
    }

    public function testAStopBeforeTheRunPreventsIt(): void
    {
        $loop = $this->loop(new Registry(), []);
        $loop->stop();
        $loop->run();

        $this->expectException(SidecarUnavailable::class); // Next run attempts to connect with no sidecar available.
        $loop->run();
    }

    public function testAWorkerCannotRunTwiceAtTheSameTime(): void
    {
        $failure = null;
        $registry = new Registry()->activity('Again', function () use (&$failure): void {
            try {
                $this->loop?->run();
            } catch (IllegalStateTransition $refused) {
                $failure = $refused;
            }
        });

        $this->serve($registry, [$this->sidecar([self::activity('Again', 1)])], stopAfter: 1);

        self::assertNotNull($failure);
    }

    public function testARefusedTokenEndsTheWorkerAtOnce(): void
    {
        $sidecar = new GrpcServer(static fn(GrpcServer $server, int $stream) => $server->end($stream, 16, 'bad token'));

        try {
            $this->serve(new Registry(), [$sidecar]);
            self::fail('The worker must terminate');
        } catch (GrpcException $refused) {
            self::assertSame(GrpcStatus::UNAUTHENTICATED, $refused->status);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWorkerRequiresRoomToReportResultsBeforeExecutingWork(bool $initial): void
    {
        $limit = static fn(GrpcServer $server) => $server->write(
            \Dapr\Grpc\Internal\Http2\Frame::SETTINGS, 0, 0, pack('nN', 3, 1),
        );
        $sidecar = new GrpcServer(static function (GrpcServer $server, int $stream, string $path) use ($initial, $limit): void {
            if ($path === self::HELLO) {
                self::answer($server, $stream);
                return;
            }
            $server->respond($stream, self::activity('Charge', 1));
            if (!$initial) {
                $limit($server);
            }
        });
        if ($initial) {
            $limit($sidecar);
        }
        $ran = false;
        $registry = new Registry()->activity('Charge', static function () use (&$ran, $sidecar): void {
            $ran = true;
            $sidecar->close();
        });

        try {
            $this->serve($registry, [$sidecar]);
            self::fail('Incompatible connection accepted');
        } catch (DaprException $failure) {
            self::assertFalse($ran);
            self::assertStringContainsString('concurrent HTTP/2 streams', $failure->getMessage());
        }
    }

    public function testTwoStreamsCanCarryMoreThanOneWorkerSlot(): void
    {
        $sidecar = $this->sidecar([self::activity('Count', 1), self::activity('Count', 2)]);
        $sidecar->write(\Dapr\Grpc\Internal\Http2\Frame::SETTINGS, 0, 0, pack('nN', 3, 2));
        $this->serve(new Registry()->activity('Count', static fn() => 1), [$sidecar], stopAfter: 2, concurrency: 2);
        self::assertSame([1, 2], array_column($this->reported, 'taskId'));
    }

    public function testAResultTheSidecarCannotTakeFailsTheActivity(): void
    {
        $registry = new Registry()->activity('Large', static fn(): string => 'large');
        $sidecar = $this->sidecar([self::activity('Large', 7)], refuseFirst: 8, reason: 'grpc: received message larger than max (5000000 vs. 4194304)');

        $this->serve($registry, [$sidecar], stopAfter: 1);

        self::assertSame(7, $this->reported[0]['taskId']);
        self::assertSame('token-7', $this->reported[0]['completionToken']);
        self::assertArrayNotHasKey('result', $this->reported[0]);
        self::assertStringContainsString('too large', $this->reported[0]['failureDetails']['errorMessage']);
        self::assertTrue($this->reported[0]['failureDetails']['isNonRetriable']);
    }

    public function testAResultRefusedForAnotherReasonDoesNotStopTheWorker(): void
    {
        $registry = new Registry()->activity('Double', static fn($_, int $number): int => $number * 2);
        $sidecar = $this->sidecar([self::activity('Double', 1, '1'), self::activity('Double', 2, '2')], refuseFirst: 5);

        $this->serve($registry, [$sidecar], stopAfter: 1);

        self::assertSame([2], array_column($this->reported, 'taskId'));
    }

    public function testRejectedCredentialsOnCompletionStopTheWorker(): void
    {
        $items = [self::activity('Count', 1), self::activity('Count', 2)];
        $this->expectException(GrpcException::class);
        $this->expectExceptionMessage('UNAUTHENTICATED');
        $this->serve(new Registry()->activity('Count', static fn() => 1), [$this->sidecar($items, refuseFirst: 16)], stopAfter: 1);
    }

    public function testBuildingAWorkerOnlyFreezesTheRegistryOnSuccess(): void
    {
        $registry = new Registry();
        try {
            WorkflowWorker::inProcess($registry, 0);
            self::fail('Invalid concurrency accepted');
        } catch (InvalidArgumentException) {
            $registry->activity('Count', static fn() => 1);
        }
        WorkflowWorker::inProcess($registry);
        $refused = 0;
        foreach ([$registry->activity(...), $registry->workflow(...)] as $register) {
            try {
                $register('Late', static fn() => 2);
            } catch (IllegalStateTransition) {
                $refused++;
            }
        }
        self::assertSame(2, $refused, 'Other workers of the process would not know a late one');
    }

    public function testANameIsRegisteredOnlyOnce(): void
    {
        $registry = new Registry()->activity('Same', static fn() => 1)->workflow('Same', static fn() => 1);
        foreach ([$registry->activity(...), $registry->workflow(...)] as $register) {
            try {
                $register('Same', static fn() => 2);
                self::fail('One of them would never run');
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString("'Same' is already registered", $refused->getMessage());
            }
        }
    }

    public function testFrameworkServiceIdsTakePrecedenceOverFunctionNames(): void
    {
        $resolver = new class implements \Dapr\AppCallback\Internal\HandlerResolver {
            public function resolve(string $id): object
            {
                return static fn() => $id;
            }
        };
        $services = Registry::ofServices($resolver)->activity('Count', 'count');
        self::assertSame('count', $services->handlers()->activity('Count')());
        self::assertSame(2, new Registry()->activity('Count', 'count')->handlers()->activity('Count')([1, 2]));
    }

    public function testAnItemThatCannotBeExecutedDoesNotDisturbTheOthers(): void
    {
        $executor = new class(new Registry()->activity('Good', static fn(): string => 'ok')) implements WorkItemExecutor {
            public function __construct(
                private readonly Registry $registry,
            ) {}

            #[\Override]
            public function execute(string $workItem, Closure $isWanted): ?\Dapr\Workflow\Internal\Worker\WorkItemResult
            {
                return str_contains($workItem, 'Bad')
                    ? throw new DaprException('cannot be executed')
                    : new LocalExecutor($this->registry, new NullLogger())->execute($workItem);
            }
        };
        $sidecar = $this->sidecar([self::activity('Bad', 1), 'no work item', self::activity('Good', 2)], stopAfter: 1);
        $this->loop = $this->loop($executor, [$sidecar]);
        $this->loop->run();

        self::assertSame([2], array_column($this->reported, 'taskId'));
    }

    /**
     * The sidecar delivers the item again.
     */
    #[TestWith([14, 'unavailable'])]
    #[TestWith([8, 'quota exceeded'])]
    public function testAResultThatMayNotHaveArrivedIsWorkedOutAgain(int $status, string $reason): void
    {
        $runs = 0;
        $registry = new Registry()->activity('Count', static function () use (&$runs): int {
            return ++$runs;
        });
        $item = self::activity('Count', 1);

        $this->serve($registry, [$this->sidecar([$item], refuseFirst: $status, reason: $reason), $this->sidecar([$item])], stopAfter: 1);

        self::assertSame('2', $this->reported[0]['result']['value']);
    }
}
