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
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Dapr\Workflow\Internal\Worker\LocalExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemExecutor;
use Dapr\Workflow\Internal\Worker\WorkItemKind;
use Dapr\Workflow\Internal\Worker\WorkItemLoop;
use Dapr\Workflow\Internal\Worker\WorkItemSignature;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowWorker;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// @mago-expect lint:too-many-methods — one test per event in the life of a worker
class WorkflowWorkerTest extends TestCase
{
    use \Dapr\Mocks\CleanDaprEnvironment;

    private const string HELLO = '/TaskHubSidecarService/Hello';
    private const string GET_WORK_ITEMS = '/TaskHubSidecarService/GetWorkItems';

    /** @var list<array<string, mixed>> results reported to the sidecar */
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
        self::assertSame(['capabilities' => [3]], $request, 'Health pings keep proxies from closing the stream');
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
            self::fail('The worker must terminate');
        } catch (GrpcException $refused) {
            self::assertSame(GrpcStatus::UNAUTHENTICATED, $refused->status);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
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

    public function testQuotaExhaustionDoesNotTurnSuccessIntoPermanentFailure(): void
    {
        $items = [self::activity('Count', 1)];
        $this->serve(new Registry()->activity('Count', static fn() => 1), [
            $this->sidecar($items, refuseFirst: 8, reason: 'quota exceeded'),
            $this->sidecar($items),
        ], stopAfter: 1);
        self::assertSame('1', $this->reported[0]['result']['value']);
    }

    public function testReusingTheBuilderDoesNotChangeAnExistingHandlersSecret(): void
    {
        $builder = new DaprAppBuilder();
        $first = $builder->workflows(new Registry()->activity('Count', static fn() => 1), 'one')->build();
        $second = $builder->workflows(new Registry()->activity('Count', static fn() => 2), 'two')->build();
        $item = self::activity('Count', 1);
        self::assertSame(401, $first->handle(self::signed($item, 'two'))->getStatusCode());
        self::assertSame(200, $first->handle(self::signed($item, 'one'))->getStatusCode());
        self::assertSame(200, $second->handle(self::signed($item, 'two'))->getStatusCode());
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
        $this->expectException(IllegalStateTransition::class);
        $registry->activity('Late', static fn() => 2);
    }

    public function testFrameworkServiceIdsTakePrecedenceOverFunctionNames(): void
    {
        $resolver = new class implements \Dapr\AppCallback\HandlerResolver {
            public function resolve(string $id): object
            {
                return static fn() => $id;
            }
        };
        $services = new Registry($resolver)->activity('Count', 'count');
        self::assertSame('count', $services->handlers()->activity('Count')());
        self::assertSame(2, new Registry()->activity('Count', 'count')->handlers()->activity('Count')([1, 2]));
    }

    public function testTheWorkflowRouteRemainsAvailableToAppsWithoutWorkflows(): void
    {
        $callbacks = new \Dapr\Bridge\Laravel\Internal\CallbackSettingsReader([])->callbacks();
        $app = new DaprAppBuilder()->callbacks($callbacks)->invocation('dapr/workflow/work-item', static fn() => 1)->build();
        self::assertContains(HttpExecutor::PATH, array_column($app->routes(), 'path'));
        $this->expectException(InvalidArgumentException::class);
        new DaprAppBuilder()->workflows(new Registry())->invocation('dapr/workflow/work-item', static fn() => 1)->build();
    }

    public function testTheAppRunsTheWorkItemsItIsHanded(): void
    {
        $registry = new Registry()->activity('Double', static fn($_, int $number): int => $number * 2);
        $handler = new DaprAppBuilder()->workflows($registry, 'secret')->build();

        $done = $handler->handle(self::signed(self::activity('Double', 3, '21')));
        self::assertSame(200, $done->getStatusCode());
        self::assertSame(WorkItemKind::Activity->value, $done->getHeaderLine(HttpExecutor::KIND_HEADER));
        self::assertSame('42', new Codec()->decode('ActivityResponse', (string) $done->getBody())['result']['value']);

        $ping = new Codec()->encode('WorkItem', ['healthPing' => []]);
        self::assertSame(204, $handler->handle(self::signed($ping))->getStatusCode());
        self::assertSame(400, $handler->handle(self::signed('x'))->getStatusCode());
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
        // The app has just started, so initial connection attempts fail and are retried.
        $app = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/Fixtures/workflow-app.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            env_vars: ['APP_API_TOKEN' => 'secret'] + getenv(),
        );
        self::assertIsResource($app);
        putenv('APP_API_TOKEN=secret');
        try {
            $this->loop = $this->loop(
                new HttpExecutor("http://{$address}/", 'secret', 10.0, new NullLogger()),
                [$this->sidecar([self::activity('Where', 1)], stopAfter: 1)],
            );
            $this->loop->run();
        } finally {
            proc_terminate($app);
            proc_close($app);
        }

        self::assertSame('"cli-server"', $this->reported[0]['result']['value']);
    }

    /**
     * The sidecar adds the app token to every call it forwards, so the token alone proves nothing.
     */
    public function testWorkThatOurWorkerDidNotSignIsRefused(): void
    {
        $ran = false;
        $registry = new Registry()->activity('Charge', static function () use (&$ran): void {
            $ran = true;
        });
        $item = self::activity('Charge', 1);
        $forwarded = new ServerRequest('POST', HttpExecutor::PATH, ['dapr-api-token' => 'secret'], $item);
        $tampered = self::signed($item)->withBody(\GuzzleHttp\Psr7\Utils::streamFor(self::activity('Charge', 2)));

        foreach ([$forwarded, $tampered, self::signed($item, 'guessed')] as $request) {
            $handler = new DaprAppBuilder()->workflows($registry, 'secret')->build();
            self::assertSame(401, $handler->handle($request)->getStatusCode());
        }
        // Without a secret, requests cannot be authenticated and are rejected.
        $open = new DaprAppBuilder()->workflows($registry)->build();
        self::assertSame(401, $open->handle(self::signed($item, ''))->getStatusCode());
        self::assertFalse($ran);

        $this->expectException(InvalidArgumentException::class);
        WorkflowWorker::dispatchingTo('http://127.0.0.1:1');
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

    public function testAResultThatMayNotHaveArrivedIsWorkedOutAgain(): void
    {
        $runs = 0;
        $registry = new Registry()->activity('Count', static function () use (&$runs): int {
            return ++$runs;
        });
        $item = self::activity('Count', 1);
        $unavailable = $this->sidecar([$item], refuseFirst: 14);

        $this->serve($registry, [$unavailable, $this->sidecar([$item])], stopAfter: 1);

        self::assertSame('2', $this->reported[0]['result']['value']);
    }

    /**
     * @param list<\GuzzleHttp\Psr7\Response|Throwable> $answers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('appAnswers')]
    public function testTheAppIsAskedAgainUntilItAnswers(array $answers, string $item, bool $wanted, ?string $outcome): void
    {
        $mock = new \GuzzleHttp\Handler\MockHandler($answers);
        $executor = self::dispatcher($mock);

        try {
            $result = $executor->execute($item, static fn(): bool => $wanted && $mock->count() > 0);
            self::assertNotNull($result);
            $message = new Codec()->decode($result->kind->message(), $result->message);
            self::assertSame($outcome, $message['failureDetails']['errorType'] ?? 'result');
        } catch (DaprException) {
            self::assertNull($outcome, 'Item should remain unanswered');
        }
        self::assertCount(0, $mock);
    }

    /** @return iterable<string, array{list<mixed>, string, bool, string|null}> */
    public static function appAnswers(): iterable
    {
        $crash = new \GuzzleHttp\Psr7\Response(500);
        $done = self::activityAnswer();
        $activity = self::activity('Charge', 1);
        $turn = new Codec()->encode('WorkItem', ['workflowRequest' => ['instanceId' => 'a']]);

        yield 'mismatched activity' => [[self::activityAnswer(2), $done], $activity, true, 'result'];
        yield 'mismatched kind' => [[$done->withHeader(HttpExecutor::KIND_HEADER, 'workflow'), $done], $activity, true, 'result'];
        yield 'missing result' => [[new \GuzzleHttp\Psr7\Response(204), $done], $activity, true, 'result'];
        yield 'malformed result' => [[$done->withBody(\GuzzleHttp\Psr7\Utils::streamFor("\x80")), $done], $activity, true, 'result'];
        yield 'too large' => [[new \GuzzleHttp\Psr7\Response(413)], $activity, true, 'RequestTooLarge'];
        yield 'non-workflow response' => [[new \GuzzleHttp\Psr7\Response(200), $done], $activity, true, 'result'];
        yield 'app stopping with worker' => [[new \GuzzleHttp\Psr7\Response(503)], $activity, false, null];
        yield 'workflow turn crashing app' => [[$crash], $turn, false, null];
    }

    #[\PHPUnit\Framework\Attributes\TestWith([401, 1, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([403, 1, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([404, 1, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([204, 5, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([503, 5, false])]
    public function testDispatchFailuresReleaseTheWorkerSlot(int $status, int $attempts, bool $permanent): void
    {
        $mock = new \GuzzleHttp\Handler\MockHandler(array_fill(0, $attempts, new \GuzzleHttp\Psr7\Response($status)));
        try {
            self::dispatcher($mock)->execute(self::activity('Charge', 1), static fn() => true);
            self::fail('The item cannot be completed');
        } catch (\Dapr\Workflow\Internal\Worker\DispatchFailure $failure) {
            self::assertSame($permanent, $failure->permanent);
        }
        self::assertCount(0, $mock);
    }

    public function testAHealthPingNeverReachesTheApp(): void
    {
        $executor = self::dispatcher(new \GuzzleHttp\Handler\MockHandler());
        self::assertNull($executor->execute(new Codec()->encode('WorkItem', ['healthPing' => []]), static fn() => true));
    }

    public function testAnActivityThatKeepsCrashingTheAppFails(): void
    {
        $executor = self::dispatcher(new \GuzzleHttp\Handler\MockHandler(
            array_fill(0, 5, new \GuzzleHttp\Psr7\Response(500)),
        ));
        $result = $executor->execute(self::activity('Charge', 9), static fn(): bool => true);

        $answer = new Codec()->decode('ActivityResponse', (string) $result?->message);
        self::assertSame([9, 'token-9', 'AppCrashed'], [
            $answer['taskId'],
            $answer['completionToken'],
            $answer['failureDetails']['errorType'],
        ]);
    }

    public function testAStopDuringThePauseEndsTheAttempts(): void
    {
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(503),
            new \GuzzleHttp\Psr7\Response(200, [HttpExecutor::KIND_HEADER => 'activity']),
        ]);
        $asked = 0;
        try {
            self::dispatcher($mock)->execute(self::activity('Charge', 1), static function () use (&$asked): bool {
                return ++$asked === 1;
            });
            self::fail('Item must remain unanswered');
        } catch (DaprException $failure) {
            self::assertSame(503, $failure->getStatusCode());
        }
        self::assertCount(1, $mock);
    }

    public function testTheAppTokenIsSentBesideASeparateSecret(): void
    {
        putenv('APP_API_TOKEN=app-token');
        $mock = new \GuzzleHttp\Handler\MockHandler([self::activityAnswer()]);
        $item = self::activity('Charge', 1);

        self::dispatcher($mock)->execute($item, static fn(): bool => true);

        $request = $mock->getLastRequest();
        self::assertSame('app-token', $request?->getHeaderLine('dapr-api-token'));
        self::assertSame(WorkItemSignature::of($item, 'secret'), $request->getHeaderLine(WorkItemSignature::HEADER));

        $this->expectException(InvalidArgumentException::class);
        WorkflowWorker::dispatchingTo('http://127.0.0.1:1', secret: '');
    }

    /**
     * A proxy closing the connection lets in-flight calls finish but rejects new calls.
     */
    public function testAConnectionThatTakesNoNewCallsIsReplaced(): void
    {
        $draining = new GrpcServer(static function (GrpcServer $server, int $stream, string $path): void {
            if ($path === self::HELLO) {
                self::answer($server, $stream);

                return;
            }
            $server->respond($stream);
            $server->write(\Dapr\Grpc\Internal\Http2\Frame::GOAWAY, 0, 0, pack('NN', $stream, 0));
        });
        $registry = new Registry()->activity('Charge', static fn(): string => 'ok');

        $this->serve($registry, [$draining, $this->sidecar([self::activity('Charge', 1)])], stopAfter: 1);

        self::assertCount(1, $this->reported);
    }

    /**
     * Exceeds the worker's failure threshold, with work whose result can no longer be reported.
     *
     * @param Closure(GrpcServer, int, string): void $close called for every call except Hello
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('orderlyCloses')]
    public function testConnectionsThatCloseInGoodOrderAreNoFailures(Closure $close): void
    {
        $draining = static fn(): GrpcServer => new GrpcServer(static function (GrpcServer $server, int $stream, string $path) use ($close): void {
            $path === self::HELLO ? self::answer($server, $stream) : $close($server, $stream, $path);
        });

        $ran = $this->serveLongWork(array_map($draining, range(1, 6)));

        self::assertNotContains('buffered', $ran, 'Buffered item result cannot be reported');
    }

    /** @return iterable<string, array{Closure(GrpcServer, int, string): void}> */
    public static function orderlyCloses(): iterable
    {
        $goAway = static fn(int $last): string => \Dapr\Grpc\Internal\Http2\Frame::encode(7, 0, 0, pack('NN', $last, 0));
        $items = static fn(GrpcServer $server, int $stream) => $server->respond(
            $stream,
            self::activity('Long', 1),
            self::activity('Buffered', 2),
        );

        yield 'open calls may finish' => [static function (GrpcServer $server, int $stream) use ($items, $goAway): void {
            $items($server, $stream);
            $server->raw($goAway($stream));
        }];
        yield 'open calls end with GOAWAY' => [static function (GrpcServer $server, int $stream) use ($items, $goAway): void {
            $items($server, $stream);
            $end = \Dapr\Grpc\Internal\Http2\Frame::encode(1, 5, $stream, GrpcServer::block(['grpc-status' => '0']));
            $server->raw($goAway($stream) . $end);
        }];
        yield 'socket closes immediately' => [static function (GrpcServer $server, int $stream) use ($items, $goAway): void {
            $items($server, $stream);
            $server->close($goAway($stream));
        }];
        yield 'result in flight' => [static function (GrpcServer $server, int $stream, string $path) use ($goAway): void {
            $path === self::GET_WORK_ITEMS
                ? $server->respond($stream, self::activity('Last', 1))
                : $server->raw($goAway($stream - 2));
        }];
    }

    public function testALostConnectionEndsTheWorkThatCannotBeReported(): void
    {
        $lost = new GrpcServer(static function (GrpcServer $server, int $stream, string $path): void {
            if ($path === self::HELLO) {
                self::answer($server, $stream);

                return;
            }
            $server->respond($stream, self::activity('Long', 1), self::activity('Buffered', 2));
            $server->close();
        });

        self::assertSame(['long', 'last'], $this->serveLongWork([$lost]));
    }

    /**
     * A proxy may end the stream while keeping the connection open; the sidecar rejects results in that case too.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([0])]
    #[\PHPUnit\Framework\Attributes\TestWith([14])]
    public function testAStreamThatEndsAloneEndsTheWorkFromIt(int $status): void
    {
        $ended = new GrpcServer(static function (GrpcServer $server, int $stream, string $path) use ($status): void {
            self::assertStringNotContainsString('Complete', $path);
            if ($path === self::HELLO) {
                self::answer($server, $stream);

                return;
            }
            $server->respond($stream, self::activity('Long', 1), self::activity('Buffered', 2));
            $server->end($stream, $status);
        });

        self::assertNotContains('buffered', $this->serveLongWork([$ended]));
    }

    public function testAnItemThatArrivesWithAStopIsLeftToTheNextWorker(): void
    {
        $ran = [];
        $registry = new Registry()->activity('Stop', function (int|\Dapr\Workflow\ActivityContext $_, int $number) use (&$ran): void {
            $ran[] = $number;
            Concurrent::delay(0.02);
            // Not read before the round in which this slot resumes
            $frame = pack('CNa*', 0, strlen($item = self::activity('Stop', 2, '2')), $item);
            fwrite(
                new ReflectionProperty(GrpcServer::class, 'socket')->getValue($this->sidecars[0]),
                \Dapr\Grpc\Internal\Http2\Frame::encode(0, 0, 3, $frame),
            );
            $this->sidecars[0]->client->tick();
            $this->loop?->stop();
        });

        $this->serve($registry, [$this->sidecar([self::activity('Stop', 1, '1')])], concurrency: 2);

        self::assertSame([1], $ran);
    }

    public function testConnectionsThatEndWithAnErrorAreFailures(): void
    {
        $broken = static fn(): GrpcServer => new GrpcServer(static function (GrpcServer $server, int $stream, string $path): void {
            $path === self::HELLO
                ? self::answer($server, $stream)
                : $server->write(\Dapr\Grpc\Internal\Http2\Frame::GOAWAY, 0, 0, pack('NN', $stream, 11));
        });

        $this->expectException(SidecarUnavailable::class);
        $this->expectExceptionMessage('HTTP/2 error 11');
        $this->serve(new Registry(), array_map($broken, range(1, 5)));
    }

    public function testAConnectionThatClosesDuringAStopEndsTheWorkOnIt(): void
    {
        $draining = new GrpcServer(function (GrpcServer $server, int $stream, string $path): void {
            if ($path === self::HELLO) {
                self::answer($server, $stream);

                return;
            }
            $server->respond($stream, self::activity('Long', 1));
            $this->loop?->stop();
            $server->write(\Dapr\Grpc\Internal\Http2\Frame::GOAWAY, 0, 0, pack('NN', $stream, 0));
        });

        self::assertContains($this->serveLongWork([$draining], isStopped: true), [['long'], []]);
    }

    /**
     * @param list<GrpcServer> $sidecars each delivers work that must not delay the next connection
     *
     * @return list<string> the activities that began
     */
    private function serveLongWork(array $sidecars, bool $isStopped = false): array
    {
        $ran = [];
        $registry = new Registry()
            ->activity('Long', static function () use (&$ran): void {
                $ran[] = 'long';
                Concurrent::delay(20);
            })
            ->activity('Buffered', static function () use (&$ran): void {
                $ran[] = 'buffered';
            })
            ->activity('Last', static function () use (&$ran): void {
                $ran[] = 'last';
            });
        $began = hrtime(true);

        $this->serve($registry, [...$sidecars, $this->sidecar([self::activity('Last', 3)])], stopAfter: 1);

        self::assertSame($isStopped ? [] : [3], array_column($this->reported, 'taskId'));
        self::assertLessThan(5, (hrtime(true) - $began) / 1e9);

        return $ran;
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    public function testOneSignalStopsAllWorkersOfTheProcess(): void
    {
        $before = pcntl_signal_get_handler(SIGTERM);
        $ours = static function (): void {};
        pcntl_signal(SIGTERM, $ours);
        $registry = new Registry()->activity('Signal', static function (): void {
            Concurrent::delay(0.02);
            // Twice, as when a parent process passes on the signal that the whole group got
            posix_kill(posix_getpid(), SIGTERM);
            posix_kill(posix_getpid(), SIGTERM);
            Concurrent::delay(0.02);
        });
        $first = $this->loop($registry, [$busy = $this->sidecar([self::activity('Signal', 1)])]);
        $second = $this->loop($registry, [$quiet = $this->sidecar([])]);
        $this->sidecars = [$busy, $quiet];

        try {
            Concurrent::all($first->run(...), $second->run(...));

            self::assertCount(1, $this->reported);
            self::assertSame($ours, pcntl_signal_get_handler(SIGTERM));
        } finally {
            pcntl_signal(SIGTERM, $before);
        }
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    public function testAFailureAfterASignalAlsoWaitsForItsRepeats(): void
    {
        $previous = pcntl_signal_get_handler(SIGTERM);
        $refusing = new GrpcServer(static function (GrpcServer $server, int $stream): void {
            posix_kill(posix_getpid(), SIGTERM);
            $server->end($stream, 16, 'no token');
        });
        $began = hrtime(true);
        try {
            $this->serve(new Registry(), [$refusing]);
            self::fail('Expected the rejected token to throw');
        } catch (GrpcException $failure) {
            self::assertSame(GrpcStatus::UNAUTHENTICATED, $failure->status);
        }

        self::assertGreaterThan(0.45, (hrtime(true) - $began) / 1e9);
        self::assertSame($previous, pcntl_signal_get_handler(SIGTERM));
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    public function testHandlersOfTheAppAndIgnoredSignalsAreLeftAlone(): void
    {
        $previous = [SIGTERM => pcntl_signal_get_handler(SIGTERM), SIGINT => pcntl_signal_get_handler(SIGINT)];
        $loop = $this->loop(new Registry(), []);
        $worker = new ReflectionProperty($loop, 'worker')->getValue($loop);
        $ofTheApp = static function (): void {};
        try {
            pcntl_signal(SIGINT, SIG_IGN);
            \Dapr\Worker\Internal\StopSignals::watch($worker);
            self::assertSame(SIG_IGN, pcntl_signal_get_handler(SIGINT));
            pcntl_signal(SIGTERM, $ofTheApp);
            \Dapr\Worker\Internal\StopSignals::unwatch($worker);
            self::assertSame($ofTheApp, pcntl_signal_get_handler(SIGTERM));
        } finally {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
        }
    }

    /**
     * Repeated signals do not end the process while it stops, and a later one always does.
     */
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\TestWith(['repeated', '[true,false]'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['hanging', ''])]
    #[\PHPUnit\Framework\Attributes\TestWith(['hanging with a previous handler', ''])]
    #[\PHPUnit\Framework\Attributes\TestWith(['overlapping', '[true,false]'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['overlapping at once', '[true,false]'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['hanging after an overlap', ''])]
    public function testALaterSignalEndsTheProcess(string $case, string $output): void
    {
        $process = proc_open(
            ['timeout', '-s', 'KILL', '5', PHP_BINARY, __DIR__ . '/Fixtures/signalled-worker.php', $case],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        self::assertSame($output, stream_get_contents($pipes[1]));
        // `timeout` ends the way its child did, which PHP reports as the plain signal number or as the shell's status
        self::assertContains(proc_close($process), [SIGTERM, 128 + SIGTERM]);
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
     * @param int $refuseFirst gRPC status code returned for the first reported result
     */
    private function sidecar(array $items, int $refuseFirst = 0, ?int $stopAfter = null, string $reason = 'refused'): GrpcServer
    {
        $this->stopAfter = $stopAfter;

        return new GrpcServer(function (GrpcServer $server, int $stream, string $path, string $message) use (
            $items,
            &$refuseFirst,
            $reason,
        ): void {
            if ($path === self::GET_WORK_ITEMS) {
                $server->respond($stream, ...$items);

                return;
            }
            if ($path !== self::HELLO && $refuseFirst !== 0) {
                [$status, $refuseFirst] = [$refuseFirst, 0];
                $server->end($stream, $status, $reason);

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

    private static function activityAnswer(int $id = 1): \GuzzleHttp\Psr7\Response
    {
        return new \GuzzleHttp\Psr7\Response(200, [HttpExecutor::KIND_HEADER => 'activity'],
            new Codec()->encode('ActivityResponse', ['taskId' => $id, 'completionToken' => "token-{$id}"]));
    }

    private static function dispatcher(\GuzzleHttp\Handler\MockHandler $app): HttpExecutor
    {
        $executor = new HttpExecutor('http://app', 'secret', 1.0, new NullLogger(), firstDelay: 0.001);
        $transport = new ReflectionProperty($executor, 'app')->getValue($executor);
        $client = new ReflectionProperty($transport, 'client')->getValue($transport);
        $client->getConfig('handler')->setHandler($app);

        return $executor;
    }

    private static function signed(string $workItem, string $secret = 'secret'): ServerRequest
    {
        return new ServerRequest('POST', HttpExecutor::PATH, [
            WorkItemSignature::HEADER => WorkItemSignature::of($workItem, $secret),
        ], $workItem);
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
