<?php

declare(strict_types=1);

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\GrpcException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\GrpcStatus;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Mocks\GrpcServer;
use Dapr\Workflow\Runtime\HttpExecutor;
use Dapr\Workflow\Runtime\LocalExecutor;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkflowWorker;
use Dapr\Workflow\Runtime\WorkItemExecutor;
use Dapr\Workflow\Runtime\WorkItemKind;
use Dapr\Workflow\Runtime\WorkItemLoop;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// @mago-expect lint:too-many-methods — one test per event in the life of a worker
class WorkflowWorkerTest extends TestCase
{
    private const string HELLO = '/TaskHubSidecarService/Hello';
    private const string GET_WORK_ITEMS = '/TaskHubSidecarService/GetWorkItems';

    /** @var list<array<string, mixed>> the results the sidecar got */
    private array $reported = [];

    private ?WorkItemLoop $loop = null;

    public function testTheWorkerServesItemsAndReportsTheirResults(): void
    {
        $registry = new Registry()->activity('Double', static fn($_, int $number): int => $number * 2);
        $sidecar = $this->sidecar([self::activity('Double', 1, '4'), self::activity('Double', 2, '5')]);

        $this->serve($registry, [$sidecar], stopAfter: 2);

        self::assertSame(['8', '10'], array_map(static fn(array $r): string => $r['result']['value'], $this->reported));
        self::assertSame([1, 2], array_column($this->reported, 'taskId'));
        $request = new Codec()->decode('GetWorkItemsRequest', $sidecar->messages[3][0]);
        self::assertSame(['capabilities' => [3]], $request, 'health pings keep proxies from closing the stream');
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

    public function testAStopBeforeTheRunPreventsIt(): void
    {
        $loop = $this->loop(new Registry(), []);
        $loop->stop();
        $loop->run();

        $this->expectException(SidecarUnavailable::class); // the next run connects, and there is no sidecar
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

    public function testALostConnectionIsOpenedAgain(): void
    {
        $registry = new Registry()->activity('Double', static fn($_, int $number): int => $number * 2);
        $lost = new GrpcServer(static function (GrpcServer $server, int $stream, string $path): void {
            $path === self::HELLO ? self::answer($server, $stream) : $server->close();
        });

        $this->serve($registry, [$lost, $this->sidecar([self::activity('Double', 1, '4')])], stopAfter: 1);

        self::assertCount(1, $this->reported);
    }

    public function testARefusedTokenEndsTheWorkerAtOnce(): void
    {
        $sidecar = new GrpcServer(static fn(GrpcServer $server, int $stream) => $server->end($stream, 16, 'bad token'));

        try {
            $this->serve(new Registry(), [$sidecar]);
            self::fail('The worker must give up');
        } catch (GrpcException $refused) {
            self::assertSame(GrpcStatus::UNAUTHENTICATED, $refused->status);
        }
    }

    public function testAResultTheSidecarCannotTakeFailsTheActivity(): void
    {
        $registry = new Registry()->activity('Large', static fn(): string => 'large');
        $sidecar = $this->sidecar([self::activity('Large', 7)], refuseFirst: 8);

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

    public function testTheAppRunsTheWorkItemsItIsHanded(): void
    {
        $registry = new Registry()->activity('Double', static fn($_, int $number): int => $number * 2);
        $handler = new DaprAppBuilder()->workflows($registry)->build();

        $done = $handler->handle(new ServerRequest('POST', HttpExecutor::PATH, body: self::activity('Double', 3, '21')));
        self::assertSame(200, $done->getStatusCode());
        self::assertSame(WorkItemKind::Activity->value, $done->getHeaderLine(HttpExecutor::KIND_HEADER));
        self::assertSame('42', new Codec()->decode('ActivityResponse', (string) $done->getBody())['result']['value']);

        $ping = new Codec()->encode('WorkItem', ['healthPing' => []]);
        self::assertSame(204, $handler->handle(new ServerRequest('POST', HttpExecutor::PATH, body: $ping))->getStatusCode());
        self::assertSame(400, $handler->handle(new ServerRequest('POST', HttpExecutor::PATH, body: 'x'))->getStatusCode());
        self::assertSame(404, new DaprAppBuilder()->build()->handle(new ServerRequest('POST', HttpExecutor::PATH))->getStatusCode());

        $this->expectException(IllegalStateTransition::class);
        $registry->activity('Late', static fn(): null => null);
    }

    public function testADispatchingWorkerHandsTheWorkToTheApp(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        // The app starts only now, so the first attempts find nobody: the worker repeats them
        $app = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/Fixtures/workflow-app.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            env_vars: ['APP_API_TOKEN' => 'secret'] + getenv(),
        );
        self::assertIsResource($app);
        try {
            $this->loop = $this->loop(
                new HttpExecutor("http://{$address}/", 'secret', new NullLogger()),
                [$this->sidecar([self::activity('Where', 1)], stopAfter: 1)],
            );
            $this->loop->run();
        } finally {
            proc_terminate($app);
            proc_close($app);
        }

        self::assertSame('"cli-server"', $this->reported[0]['result']['value']);
    }

    public function testTheNumberOfWorkItemsAtATimeMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WorkflowWorker::inProcess(new Registry(), concurrency: 0);
    }

    /**
     * @param list<GrpcServer> $sidecars one for each connection
     */
    private function serve(Registry $registry, array $sidecars, ?int $stopAfter = null, int $concurrency = 1): void
    {
        $this->stopAfter = $stopAfter;
        $this->loop = $this->loop($registry, $sidecars, $concurrency);
        $this->loop->run();
    }

    private ?int $stopAfter = null;

    /** @var list<GrpcServer> kept alive, because the scheduler holds its tickers weakly */
    private array $sidecars = [];

    /**
     * @param list<GrpcServer> $sidecars
     */
    private function loop(Registry|WorkItemExecutor $work, array $sidecars, int $concurrency = 1): WorkItemLoop
    {
        $this->sidecars = $sidecars;

        return new WorkItemLoop(
            static function () use (&$sidecars): Channel {
                $next = array_shift($sidecars);

                return $next === null
                    ? throw new SidecarUnavailable('no sidecar')
                    : new Channel($next->client);
            },
            $work instanceof Registry ? new LocalExecutor($work, new NullLogger()) : $work,
            $concurrency,
            new NullLogger(),
            firstDelayMs: 2,
        );
    }

    /**
     * @param list<string> $items
     * @param int $refuseFirst the status that the first reported result gets
     */
    private function sidecar(array $items, int $refuseFirst = 0, ?int $stopAfter = null): GrpcServer
    {
        $this->stopAfter = $stopAfter;

        return new GrpcServer(function (GrpcServer $server, int $stream, string $path, string $message) use (
            $items,
            &$refuseFirst,
        ): void {
            if ($path === self::GET_WORK_ITEMS) {
                $server->respond($stream, ...$items);

                return;
            }
            if ($path !== self::HELLO && $refuseFirst !== 0) {
                [$status, $refuseFirst] = [$refuseFirst, 0];
                $server->end($stream, $status, 'refused');

                return;
            }
            if ($path !== self::HELLO) {
                $this->reported[] = new Codec()->decode(WorkItemKind::Activity->message(), $message);
            }
            self::answer($server, $stream);
            if (count($this->reported) === $this->stopAfter) {
                $this->loop?->stop();
            }
        });
    }

    private static function answer(GrpcServer $server, int $stream): void
    {
        $server->respond($stream, '');
        $server->end($stream);
    }

    private static function activity(string $name, int $taskId, ?string $input = null): string
    {
        return new Codec()->encode('WorkItem', [
            'activityRequest' => [
                'name' => $name,
                'taskId' => $taskId,
                'input' => $input === null ? null : ['value' => $input],
            ],
            'completionToken' => "token-{$taskId}",
        ]);
    }
}
