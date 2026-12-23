<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors;

use Closure;
use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorWorker;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\Internal\ActorStream;
use Dapr\Actors\ReentrantConfig;
use Dapr\Actors\Reminder;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tests\Mocks\CleanDaprEnvironment;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Worker\Internal\RemoteApp;
use Dapr\Worker\Internal\StreamWorker;
use DateInterval;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

#[ActorInterface]
interface StreamedActor
{
    public function double(int $number): int;

    public function fail(): void;

    public function nap(int $milliseconds): string;

    public function ring(mixed $data = null): void;
}

final class StreamedActorHost extends AbstractActor implements StreamedActor
{
    /** @var list<string> */
    public static array $log = [];

    public static int $running = 0;

    public static int $most = 0;

    public static ?Closure $onNap = null;

    #[\Override]
    public function getType(): string
    {
        return 'Streamed';
    }

    #[\Override]
    public function double(int $number): int
    {
        self::$log[] = "double {$this->id}";

        return $number * 2;
    }

    #[\Override]
    public function fail(): void
    {
        throw new RuntimeException('broken');
    }

    #[\Override]
    public function nap(int $milliseconds): string
    {
        self::$most = max(self::$most, ++self::$running);
        (self::$onNap ?? static fn(): null => null)();
        Concurrent::delay($milliseconds / 1000);
        self::$running--;

        return 'rested';
    }

    #[\Override]
    public function ring(mixed $data = null): void
    {
        self::$log[] = 'timer ' . json_encode($data, JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void
    {
        self::$log[] = "reminder {$name} " . json_encode($data->data, JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function onDeactivation(): void
    {
        self::$log[] = "deactivated {$this->id}";
    }
}

/**
 * Actors whose calls arrive over a gRPC stream.
 */
class ActorWorkerTest extends TestCase
{
    use CleanDaprEnvironment;

    /** @var array<string, mixed> */
    private array $registration = [];

    /** @var array<string, array<string, mixed>> answers by call ID */
    private array $answers = [];

    private bool $endsStream = true;

    private ?StreamWorker $worker = null;

    /** @var list<GrpcServer> kept alive, because the scheduler holds its tickers weakly */
    private array $sidecars = [];

    #[\Override]
    protected function setUp(): void
    {
        StreamedActorHost::$log = [];
        StreamedActorHost::$running = 0;
        StreamedActorHost::$most = 0;
        StreamedActorHost::$onNap = null;
    }

    public function testEveryKindOfCallReachesTheActor(): void
    {
        $this->serve(self::app(), [
            self::invoke('1', 'double', '21', id: 'a/b %41'),
            ['reminder_request' => [
                ...self::actor('2'),
                'name' => 'wake up',
                'period' => '1h0m0s',
                'data' => self::bytes('{"why":"ü"}'),
            ]],
            ['timer_request' => [
                ...self::actor('3'),
                'name' => 'bell',
                'callback' => 'ring',
                'data' => self::bytes('[1]'),
            ]],
            ['timer_request' => [...self::actor('4'), 'name' => 'bell', 'callback' => 'ring']],
            ['deactivate_request' => self::actor('5')],
        ]);

        self::assertSame(
            ['double a/b %41', 'reminder wake up {"why":"\u00fc"}', 'timer [1]', 'timer null', 'deactivated one'],
            StreamedActorHost::$log,
        );
        self::assertSame('42', $this->answers['1']['invoke_response']['data']);
        self::assertStringStartsWith('application/json', $this->answers['1']['invoke_response']['metadata']['content-type']);
        self::assertSame(
            ['invoke_response', 'reminder_response', 'timer_response', 'timer_response', 'deactivate_response'],
            array_map(static fn(array $answer): string => (string) array_key_first($answer), array_values($this->answers)),
        );
    }

    public function testFailuresAreReportedWithTheirKind(): void
    {
        $this->serve(self::app(), [
            self::invoke('thrown', 'fail'),
            self::invoke('method', 'missing'),
            ['invoke_request' => [...self::actor('type'), 'actor_type' => 'Unknown', 'method' => 'double', 'data' => '1']],
        ]);

        self::assertSame(
            ['thrown' => 13, 'method' => 5, 'type' => 5],
            array_map(static fn(array $answer): int => $answer['request_failed']['code'], $this->answers),
        );
        self::assertStringContainsString('ERR_CALLBACK_FAILED', $this->answers['thrown']['request_failed']['message']);
    }

    #[TestWith([400, 3])]
    #[TestWith([401, 16])]
    #[TestWith([404, 5])]
    #[TestWith([500, 13])]
    #[TestWith([503, 14])]
    public function testTheStatusOfTheAppBecomesAGrpcCode(int $status, int $code): void
    {
        $this->serve(
            self::fake(static fn(ServerRequestInterface $request): ResponseInterface => self::isConfig($request)
                ? new Response(200, [], '{"entities":["Streamed"]}')
                : new Response($status, [], 'why')),
            [self::invoke('1', 'double')],
        );

        self::assertSame(
            ['id' => '1', 'code' => $code, 'message' => 'why'],
            $this->answers['1']['request_failed'],
        );
    }

    public function testAnUnreachableAppFailsTheCallAndNotTheWorker(): void
    {
        $this->serve(
            self::fake(static fn(ServerRequestInterface $request): ResponseInterface => self::isConfig($request)
                ? new Response(200, [], '{"entities":["Streamed"]}')
                : throw new DaprException('connection refused')),
            [self::invoke('1', 'double'), self::invoke('2', 'double')],
        );

        self::assertSame([14, 14], array_map(
            static fn(array $answer): int => $answer['request_failed']['code'],
            array_values($this->answers),
        ));
    }

    public function testTheHeadersOfTheCallerReachTheApp(): void
    {
        putenv('APP_API_TOKEN=secret');
        $headers = [];
        $this->serve(
            self::fake(static function (ServerRequestInterface $request) use (&$headers): ResponseInterface {
                if (self::isConfig($request)) {
                    return new Response(200, [], '{"entities":["Streamed"]}');
                }
                $headers[] = array_map(
                    $request->getHeaderLine(...),
                    ['content-type', 'dapr-reentrancy-id', 'dapr-api-token', 'traceparent', 'host', 'transfer-encoding'],
                );

                return new Response();
            }),
            [
                ['invoke_request' => [...self::actor('1'), 'method' => 'double', 'metadata' => [
                    'Content-Type' => 'text/plain',
                    'Dapr-Reentrancy-Id' => 'r1',
                    'traceparent' => '00-a',
                    'host' => 'other-site',
                    'Dapr-Api-Token' => 'forged',
                    'Transfer-Encoding' => 'chunked',
                ]]],
                ['timer_request' => [...self::actor('2'), 'name' => 'bell', 'metadata' => ['Dapr-Reentrancy-Id' => 'r2']]],
            ],
        );

        self::assertSame([
            ['text/plain', 'r1', 'secret', '00-a', '', ''],
            ['application/json', 'r2', 'secret', '', '', ''],
        ], $headers);
    }

    public function testTheRegistrationCarriesTheActorConfiguration(): void
    {
        $this->serve(
            self::app(new ActorConfig(
                ['Streamed' => StreamedActorHost::class],
                idleTimeout: new DateInterval('P1DT2H3M4S'),
                drainTimeout: new DateInterval('PT30S'),
                drainEnabled: true,
                reentrantConfig: new ReentrantConfig(8),
            )),
            [self::invoke('1', 'double', '1')],
        );

        self::assertEquals([
            'entities' => ['Streamed'],
            'actor_idle_timeout' => ['seconds' => 93_784, 'nanos' => 0],
            'drain_ongoing_call_timeout' => ['seconds' => 30, 'nanos' => 0],
            'drain_rebalanced_actors' => true,
            'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8],
            'entities_config' => [],
        ], $this->registration);
    }

    public function testUnsetConfigurationIsLeftToTheSidecar(): void
    {
        $this->serve(
            self::fake(static fn(): ResponseInterface => new Response(200, [], '{"entities":["A","B"]}')),
            [self::invoke('1', 'double')],
        );

        self::assertSame(['entities' => ['A', 'B'], 'entities_config' => []], $this->registration);
    }

    #[DataProvider('unusableApps')]
    public function testAnAppWithoutActorsIsAnError(RequestHandlerInterface $app, string $message): void
    {
        $this->expectException(DaprException::class);
        $this->expectExceptionMessage($message);
        $this->serve($app, [], before: array_map(static fn(): GrpcServer => new GrpcServer(), range(1, 5)));
    }

    /** @return iterable<string, array{RequestHandlerInterface, string}> */
    public static function unusableApps(): iterable
    {
        yield 'no actors' => [new DaprAppBuilder()->build(), 'hosts no actors'];
        yield 'other app' => [self::fake(static fn(): ResponseInterface => new Response(200, [], '<html>')), 'HTTP 200'];
        yield 'no list' => [self::fake(static fn(): ResponseInterface => new Response(200, [], '{"error":"x"}')), 'no list of entities'];
        yield 'no object' => [self::fake(static fn(): ResponseInterface => new Response(200, [], '"ok"')), 'no list of entities'];
        yield 'failing app' => [self::fake(static fn(): ResponseInterface => new Response(500)), 'HTTP 500'];
    }

    public function testTurnsProceedTogetherUpToTheConcurrency(): void
    {
        $calls = array_map(
            static fn(int $id): array => self::invoke((string) $id, 'nap', '20', id: "actor-{$id}"),
            range(1, 5),
        );
        $this->serve(self::app(), $calls, concurrency: 3);

        self::assertSame(3, StreamedActorHost::$most);
        self::assertCount(5, $this->answers);
    }

    public function testAStopAnswersTheRunningTurnFirst(): void
    {
        StreamedActorHost::$onNap = function (): void {
            $this->worker?->stop();
        };
        $this->serve(self::app(), [self::invoke('1', 'nap', '50'), self::invoke('2', 'nap', '50')]);

        self::assertSame([1], array_keys($this->answers));
        self::assertSame('"rested"', $this->answers['1']['invoke_response']['data']);
        self::assertSame([1], array_keys($this->sidecars[0]->finished), 'The stream must be half-closed');
    }

    public function testAStopDoesNotWaitForASidecarThatKeepsTheStreamOpen(): void
    {
        $this->endsStream = false; // as Dapr does while an actor is activated
        $began = hrtime(true);
        $this->serve(self::app(), [self::invoke('1', 'double', '4')]);

        self::assertLessThan(2, (hrtime(true) - $began) / 1e9);
    }

    /**
     * The sidecar sends such a call after it has given up on the running turn, for example because its caller disconnected.
     */
    #[TestWith(['a', 'b', false])]
    #[TestWith(['', '', false])]
    #[TestWith(['a', 'a', true])]
    public function testACallNestsOnlyIntoATurnOfItsOwnChain(string $running, string $incoming, bool $nests): void
    {
        $with = static fn(array $call, string $token): array => ['invoke_request' => [
            ...$call['invoke_request'],
            'metadata' => ['Dapr-Reentrancy-Id' => $token],
        ]];
        $this->serve(self::app(), [
            $with(self::invoke('1', 'nap', '30'), $running),
            $with(self::invoke('2', 'double', '4'), $incoming),
        ], concurrency: 2);

        self::assertSame('"rested"', $this->answers['1']['invoke_response']['data']);
        self::assertSame($nests ? '8' : 14, $this->answers['2']['invoke_response']['data'] ?? $this->answers['2']['request_failed']['code']);
    }

    public function testACallThatCannotBeHandledConcernsNoOther(): void
    {
        $this->serve(self::app(), [
            self::invoke('0', 'nap', '30'),
            ['invoke_request' => [...self::invoke('1', 'double', '4', 'x')['invoke_request'], 'metadata' => ['note' => "a\nb", 'my key' => 'c']]],
            ['reminder_request' => [...self::actor('2', 'y'), 'name' => 'r', 'data' => self::bytes("\"\xE9\"")]],
        ], concurrency: 3);

        self::assertSame('8', $this->answers['1']['invoke_response']['data']);
        self::assertSame(13, $this->answers['2']['request_failed']['code']);
        self::assertSame('"rested"', $this->answers['0']['invoke_response']['data']);

        $this->answers = [];
        $this->serve(self::fake(static fn(ServerRequestInterface $request): ResponseInterface => self::isConfig($request)
            ? new Response(200, [], '{"entities":["Streamed"]}')
            : new Response(500, [], "Fehler \xE9")), [self::invoke('1', 'double')]);
        self::assertSame('Fehler ?', $this->answers['1']['request_failed']['message']);
    }

    public function testAStopStillServesTheCallARunningTurnDependsOn(): void
    {
        StreamedActorHost::$onNap = function (): void {
            $this->worker?->stop();
            Concurrent::delay(0.01);
            $this->sidecars[0]->message(1, new Codec()->encode(
                'SubscribeActorEventsResponseAlpha1',
                self::invoke('nested', 'double', '4', 'other'),
            ));
        };
        $this->serve(self::app(), [self::invoke('outer', 'nap', '50')], concurrency: 2);

        self::assertSame(['nested', 'outer'], array_keys($this->answers));
        self::assertSame('8', $this->answers['nested']['invoke_response']['data']);
    }

    public function testADrainingSidecarStillGetsTheAnswer(): void
    {
        StreamedActorHost::$onNap = function (): void {
            $this->sidecars[0]->write(\Dapr\Grpc\Internal\Http2\Frame::GOAWAY, 0, 0, pack('NN', 1, 0));
        };
        $calls = [self::invoke('2', 'double', '4'), self::invoke('3', 'double', '4')]; // stops after two answers in total
        $this->serve(self::app(), $calls, before: [
            $this->sidecar([self::invoke('1', 'nap', '20'), self::invoke('never', 'nap')]),
        ]);

        self::assertSame('"rested"', $this->answers['1']['invoke_response']['data']);
        self::assertArrayNotHasKey('never', $this->answers);
    }

    public function testActorsKeptInMemoryAreDeactivatedWithTheStream(): void
    {
        $app = self::app(new ActorConfig(['Streamed' => StreamedActorHost::class], keepActive: true));
        $this->serve($app, [self::invoke('1', 'double', '1')]);

        self::assertSame(['double one', 'deactivated one'], StreamedActorHost::$log);
    }

    public function testALostConnectionIsReplaced(): void
    {
        $lost = new GrpcServer(static fn(GrpcServer $server) => $server->close());
        $this->serve(self::app(), [self::invoke('1', 'double', '4')], before: [$lost]);

        self::assertSame('8', $this->answers['1']['invoke_response']['data']);
    }

    public function testASidecarThatDrainsWithoutAnAnswerEndsTheWorker(): void
    {
        $this->expectException(SidecarUnavailable::class);
        $this->expectExceptionMessage('before it had served anything');
        $this->serve(
            self::app(),
            [],
            before: array_map(static fn(): GrpcServer => GrpcServer::drainingSilently(), range(1, 5)),
            closingTime: 0.01,
        );
    }

    public function testTheTimeForNestedCallsBeginsWithTheStop(): void
    {
        $stream = new ActorStream(self::app(), 1, new NullLogger());
        $isTooLate = new ReflectionMethod($stream, 'isTooLate');
        $stream->release();
        $stoppedAt = new ReflectionProperty($stream, 'stoppedAt');
        $first = $stoppedAt->getValue($stream);
        self::assertIsFloat($first, 'The time must not begin with the next call');
        $stream->release();
        self::assertSame($first, $stoppedAt->getValue($stream));
        self::assertFalse($isTooLate->invoke($stream));

        $stoppedAt->setValue($stream, $first - 11);
        self::assertTrue($isTooLate->invoke($stream));
    }

    public function testADispatchingWorkerPassesCallsToTheWebServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $null = ['file', '/dev/null', 'w'];
        $server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/../Fixtures/actor-app.php'],
            [1 => $null, 2 => $null],
            $pipes,
            env_vars: ['APP_API_TOKEN' => 'secret'] + getenv(),
        );
        self::assertIsResource($server);
        putenv('APP_API_TOKEN=secret');
        try {
            for ($try = 0; $try < 100 && @fsockopen('127.0.0.1', (int) substr($address, 10)) === false; $try++) {
                usleep(20_000);
            }
            $this->serve(new RemoteApp("http://{$address}", 5.0), [
                self::invoke('1', 'where', id: 'a/b'),
                self::invoke('2', 'missing'),
            ]);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        self::assertSame('"cli-server a\/b"', $this->answers['1']['invoke_response']['data']);
        self::assertSame(5, $this->answers['2']['request_failed']['code']);
    }

    public function testTheConcurrencyMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ActorWorker::inProcess(self::app(), concurrency: 0);
    }

    private static function app(?ActorConfig $config = null): RequestHandlerInterface
    {
        return new DaprAppBuilder()
            ->actorConfig($config ?? new ActorConfig(['Streamed' => StreamedActorHost::class]))
            ->build();
    }

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $respond
     */
    private static function fake(Closure $respond): RequestHandlerInterface
    {
        return new class($respond) implements RequestHandlerInterface {
            public function __construct(
                private readonly Closure $respond,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->respond)($request);
            }
        };
    }

    private static function isConfig(ServerRequestInterface $request): bool
    {
        return $request->getUri()->getPath() === '/dapr/config';
    }

    /**
     * Runs the worker until every call is answered.
     *
     * @param list<array<string, array<string, mixed>>> $calls
     * @param list<GrpcServer> $before sidecars that the worker meets first
     */
    private function serve(
        RequestHandlerInterface $app,
        array $calls,
        int $concurrency = 1,
        array $before = [],
        float $closingTime = 0.5,
    ): void {
        $this->sidecars = [...$before, $this->sidecar($calls)];
        $next = 0;
        $this->worker = new StreamWorker(
            'actor',
            function () use (&$next): Channel {
                return new Channel($this->sidecars[$next++]->client);
            },
            new ActorStream($app, $concurrency, new NullLogger(), $closingTime),
            new NullLogger(),
            firstDelayMs: 2,
        );
        $this->worker->run();
    }

    /**
     * @param list<array<string, array<string, mixed>>> $calls
     */
    private function sidecar(array $calls): GrpcServer
    {
        return new GrpcServer(function (GrpcServer $server, int $stream, string $path, string $bytes) use (
            $calls,
        ): void {
            self::assertSame('/dapr.proto.runtime.v1.Dapr/SubscribeActorEventsAlpha1', $path);
            $codec = new Codec();
            $message = $codec->decode('SubscribeActorEventsRequestAlpha1', $bytes);
            if (array_key_exists('initial_request', $message)) {
                $this->registration = $message['initial_request'];
                $server->respond($stream, ...array_map(
                    static fn(array $sent): string => $codec->encode('SubscribeActorEventsResponseAlpha1', $sent),
                    [['initial_response' => []], ...$calls],
                ));

                return;
            }
            $this->answers[(string) current($message)['id']] = $message;
            if (count($this->answers) === count($calls)) {
                $this->worker?->stop();
            }
        }, onFinish: fn(GrpcServer $server, int $stream) => $this->endsStream ? $server->end($stream) : null);
    }

    /**
     * @return array{id: string, actor_type: string, actor_id: string}
     */
    private static function actor(string $call, string $id = 'one'): array
    {
        return ['id' => $call, 'actor_type' => 'Streamed', 'actor_id' => $id];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function invoke(string $call, string $method, string $data = '', string $id = 'one'): array
    {
        return ['invoke_request' => [...self::actor($call, $id), 'method' => $method, 'data' => $data]];
    }

    /**
     * @return array{type_url: string, value: string}
     */
    private static function bytes(string $json): array
    {
        return [
            'type_url' => 'type.googleapis.com/google.protobuf.BytesValue',
            'value' => new Codec()->encode('BytesValue', ['value' => $json]),
        ];
    }
}
