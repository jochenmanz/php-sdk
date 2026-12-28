<?php

declare(strict_types=1);

namespace Dapr\Tests\PubSub;

use Closure;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Internal\TopicStreams;
use Dapr\PubSub\RoutingRule;
use Dapr\PubSub\Subscription;
use Dapr\PubSub\TopicWorker;
use Dapr\Tests\Mocks\GrpcServer;
use Dapr\Tests\Mocks\WebServer;
use Dapr\Worker\Internal\RemoteApp;
use Dapr\Worker\Internal\StreamWorker;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Events that arrive over gRPC streams and are handled by the app's topic handlers.
 */
class TopicWorkerTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    /** @var list<TopicEvent> */
    private array $events = [];

    /** @var list<array{topic: string, id: string, status: int}> */
    private array $confirmed = [];

    /** @var array<int, array<string, mixed>> initial requests by stream */
    private array $subscriptions = [];

    private ?StreamWorker $worker = null;

    /** @var list<GrpcServer> kept alive, because the scheduler holds its tickers weakly */
    private array $sidecars = [];

    public function testEventsReachTheHandlerAndAreConfirmedAlsoAfterALostConnection(): void
    {
        putenv('APP_API_TOKEN=secret');
        $statuses = ['a' => null, 'b' => DeliveryStatus::Retry, 'c' => DeliveryStatus::Drop];
        $app = $this->app(new Subscription('pubsub', 'orders', deadLetterTopic: 'dead', metadata: ['x' => 'y']), static fn(
            TopicEvent $event,
        ): ?DeliveryStatus => array_key_exists($event->event->id, $statuses)
            ? $statuses[$event->event->id]
            : throw new RuntimeException('handler failed'));
        $this->receive($app, ['orders' => [
            self::event('a'),
            self::event('b'),
            self::event('c'),
            self::event('d'),
            self::event(''),
        ]], stopAfter: 5, before: [new GrpcServer(static fn(GrpcServer $server) => $server->close())]);

        self::assertSame(
            [['a', 0], ['b', 1], ['c', 2], ['d', 1], ['', 2]],
            array_map(static fn(array $done): array => [$done['id'], $done['status']], $this->confirmed),
        );
        self::assertEquals([1 => [
            'pubsub_name' => 'pubsub',
            'topic' => 'orders',
            'metadata' => ['x' => 'y'],
            'dead_letter_topic' => 'dead',
        ]], $this->subscriptions);
    }

    #[DataProvider('payloads')]
    public function testAnEventArrivesAsItWouldOverHttp(string $type, string $data, mixed $expected): void
    {
        $extensions = ['fields' => [
            'time' => ['string_value' => '2026-12-23T10:00:00Z'],
            'traceid' => ['string_value' => ''],
            'traceparent' => ['string_value' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'],
            'authorization' => ['string_value' => 'by the publisher'],
        ]];
        $this->receive($this->app(new Subscription('pubsub', 'orders')), ['orders' => [
            [...self::event('a'), 'data_content_type' => $type, 'data' => $data, 'extensions' => $extensions],
        ]], stopAfter: 1);

        [$event] = $this->events;
        self::assertSame($expected, $event->event->data);
        self::assertSame([$type, 'shop', 'order.placed', 'orders', 'pubsub', '2026-12-23T10:00:00+00:00', null], [
            $event->event->dataContentType,
            $event->event->source,
            $event->event->type,
            $event->event->topic,
            $event->event->pubsubName,
            $event->event->time?->format(DATE_ATOM),
            $event->event->traceId,
        ]);
        self::assertStringStartsWith('00-0af', $event->metadata['traceparent']);
        self::assertArrayNotHasKey('authorization', $event->metadata, 'Only the trace of a publisher belongs into the headers');
        self::assertSame('by the publisher', $event->event->extensions['authorization']);
    }

    /** @return iterable<string, array{string, string, mixed}> */
    public static function payloads(): iterable
    {
        yield 'JSON' => ['application/json', '{"id":7}', ['id' => 7]];
        yield 'JSON with a suffix and charset' => ['application/vnd.shop+json; charset=utf-8', '[1]', [1]];
        yield 'JSON in another case' => ['Application/JSON', '{"id":7}', ['id' => 7]];
        yield 'JSON null, which Dapr leaves out' => ['application/json', '', null];
        yield 'JSON null with a charset' => ['application/json; charset=utf-8', '', null];
        yield 'invalid JSON' => ['application/json', '{', '{'];
        yield 'text that looks like JSON' => ['text/plain', '7', '7'];
        yield 'binary' => ['image/png', "\xFF\x00", "\xFF\x00"];
    }

    public function testAnEventThatCannotBeHandledConcernsNoOther(): void
    {
        $broken = ['fields' => ['traceparent' => ['string_value' => "00-a\r\nx: y"], 'tracestate' => ['string_value' => 'ü']]];
        $this->receive($this->app(new Subscription('pubsub', 'orders')), ['orders' => [
            [...self::event('trace'), 'extensions' => $broken],
            // Dapr leaves out a payload that it cannot pass on, so an empty one is delivered again
            [...self::event('image'), 'data_content_type' => 'image/png', 'data' => ''],
            [...self::event('own JSON'), 'data_content_type' => 'application/vnd.shop+json', 'data' => ''],
            [...self::event('patch'), 'data_content_type' => 'application/json-patch+json', 'data' => ''],
            [...self::event('no type'), 'data_content_type' => '', 'data' => ''],
            self::event('last'),
        ]], stopAfter: 6);

        self::assertSame(
            ['trace' => 0, 'image' => 1, 'own JSON' => 1, 'patch' => 1, 'no type' => 1, 'last' => 0],
            array_column($this->confirmed, 'status', 'id'),
        );
        self::assertArrayNotHasKey('traceparent', $this->events[0]->metadata);
    }

    public function testADrainingSidecarStillGetsTheConfirmation(): void
    {
        $app = $this->app(new Subscription('pubsub', 'orders'), function (TopicEvent $event): void {
            if ($event->event->id === 'a') {
                $this->sidecars[0]->write(Frame::GOAWAY, 0, 0, pack('NN', 1, 0));
                Concurrent::delay(0.03);
            }
        });
        $this->receive($app, ['orders' => [self::event('b')]], stopAfter: 2, before: [
            $this->sidecar(['orders' => [self::event('a')]], null),
        ]);

        self::assertSame([['a', 0], ['b', 0]], array_map(
            static fn(array $done): array => [$done['id'], $done['status']],
            $this->confirmed,
        ));
    }

    public function testASidecarThatDrainsWithoutAnAnswerEndsTheWorker(): void
    {
        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('before it had served anything');
        $this->receive(
            $this->app(new Subscription('pubsub', 'orders')),
            [],
            before: array_map(static fn(): GrpcServer => GrpcServer::drainingSilently(), range(1, 5)),
            closingTime: 0.01,
        );
    }

    /** @return iterable<string, array{list<Subscription>, class-string<\Throwable>, string}> */
    public static function appsThatCannotBeServed(): iterable
    {
        yield 'no subscription' => [[], DaprException::class, 'no subscriptions'];
        yield 'no handler' => [[new Subscription('pubsub', 'orders')], InvalidArgumentException::class, '--dispatch'];
        yield 'routing rules' => [
            [new Subscription('pubsub', 'orders', rules: [new RoutingRule('event.type == "x"', '/x')])],
            InvalidArgumentException::class,
            'pubsub/orders has routing rules',
        ];
    }

    /** @param list<Subscription> $subscriptions */
    #[DataProvider('appsThatCannotBeServed')]
    public function testAnAppThatCannotReceiveEventsEndsTheWorker(array $subscriptions, string $exception, string $message): void
    {
        $app = new DaprAppBuilder();
        foreach ($subscriptions as $subscription) {
            $app->topic($subscription, $subscription->rules === [] ? null : static fn(): null => null);
        }

        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        $this->receive($app->build(), [], before: array_map(static fn(): GrpcServer => new GrpcServer(), range(1, 5)));
    }

    /** @return iterable<string, array{int, string, ?string}> */
    public static function declarations(): iterable
    {
        yield 'a route' => [200, '[{"pubsubname":"pubsub","topic":"orders","route":"/orders"}]', '/orders'];
        yield 'a default route' => [200, '[{"pubsubname":"pubsub","topic":"orders","routes":{"default":"/fallback"}}]', '/fallback'];
        yield 'no route' => [200, '[{"pubsubname":"pubsub","topic":"orders"}]', '/'];
        yield 'an error in JSON' => [500, '[]', null];
    }

    /** The app behind a worker that passes its events on may be any other one. */
    #[DataProvider('declarations')]
    public function testTheAppMayDeclareItsSubscriptionsInEveryFormOfDapr(int $status, string $declared, ?string $route): void
    {
        $called = [];
        $app = new class(static function (ServerRequestInterface $request) use (&$called, $status, $declared): Response {
            if ($request->getMethod() === 'GET') {
                return new Response($status, [], $declared);
            }
            $called[] = $request->getUri()->getPath();

            return new Response(200);
        }) implements RequestHandlerInterface {
            public function __construct(
                private readonly Closure $answer,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->answer)($request);
            }
        };
        if ($route === null) {
            $this->expectException(DaprException::class);
            $this->expectExceptionMessage('HTTP 500 for /dapr/subscribe');
        }
        $this->receive($app, ['orders' => [self::event('a')]], stopAfter: 1, before: $route === null
            ? array_map(static fn(): GrpcServer => new GrpcServer(), range(1, 5))
            : []);

        self::assertSame([$route], $called);
    }

    /** @return iterable<string, array{int, string, int}> */
    public static function responses(): iterable
    {
        [$success, $retry, $drop] = [0, 1, 2];
        yield 'any success' => [204, '', $success];
        yield 'a body that is no status' => [200, 'thanks', $success];
        yield 'a status' => [200, '{"status":"DROP"}', $drop];
        yield 'a status after a blank line' => [200, "\n{\"status\":\"DROP\"}", $drop];
        yield 'a status that is no text' => [200, '{"status":1}', $retry];
        yield 'JSON that breaks off' => [200, '{"status":"DROP"', $success];
        yield 'an unknown status' => [200, '{"status":"LATER"}', $retry];
        yield 'names in another case, as Go reads them' => [200, '{"Statuses":[{"Status":"DROP"}]}', $drop];
        yield 'a warning of PHP behind the status' => [200, '{"status":"RETRY"}<br><b>Warning</b>: {x} in y.php', $retry];
        yield 'not found' => [404, '', $drop];
        yield 'unauthorized' => [401, '', $retry];
        yield 'a failure that claims success' => [500, '{"status":"SUCCESS"}', $retry];
    }

    #[DataProvider('responses')]
    public function testTheResponseOfTheAppIsReadAsTheSidecarReadsIt(int $code, string $body, int $status): void
    {
        $app = $this->app(new Subscription('pubsub', 'orders'));
        $this->receive(new class($app, new Response($code, [], $body)) implements RequestHandlerInterface {
            public function __construct(
                private readonly RequestHandlerInterface $app,
                private readonly ResponseInterface $response,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $request->getMethod() === 'POST' ? $this->response : $this->app->handle($request);
            }
        }, ['orders' => [self::event('a')]], stopAfter: 1);

        self::assertSame($status, $this->confirmed[0]['status']);
    }

    public function testBulkAndRawRoutesGetTheirEnvelope(): void
    {
        $handler = function (TopicEvent $event): void {
            $this->events[] = $event;
        };
        $app = new DaprAppBuilder()
            ->topic(new Subscription('pubsub', 'bulk', bulkSubscribe: new BulkSubscribe()), $handler)
            ->topic(new Subscription(
                'pubsub',
                'raw',
                metadata: ['rawPayload' => 'true'],
                bulkSubscribe: new BulkSubscribe(),
            ), $handler)
            ->build();
        $this->receive($app, [
            'bulk' => [self::event('b')],
            'raw' => [[...self::event('r'), 'data_content_type' => 'application/octet-stream', 'data' => '{"x":1}']],
        ], stopAfter: 2);

        $data = [];
        foreach ($this->events as $event) {
            $data[$event->topic] = [$event->entryId, $event->event->data, $event->event->dataContentType];
        }
        ksort($data);
        self::assertSame(['bulk' => ['b', ['n' => 1], 'application/json'], 'raw' => ['r', '{"x":1}', 'application/octet-stream']], $data);
        self::assertEqualsCanonicalizing([['topic' => 'bulk', 'id' => 'b', 'status' => 0], ['topic' => 'raw', 'id' => 'r', 'status' => 0]], $this->confirmed);
    }

    public function testAStopConfirmsTheEventInProgressAndLeavesTheOthersToTheBroker(): void
    {
        $app = new DaprAppBuilder()
            ->topic(new Subscription('pubsub', 'orders'), function (TopicEvent $event): void {
                $this->worker?->stop();
                Concurrent::delay(0.05);
            })
            ->topic(new Subscription('pubsub', 'quiet'), static fn(): null => null)
            ->build();
        $began = hrtime(true);
        $this->receive($app, ['orders' => [self::event('a'), self::event('b')]]);

        self::assertSame(['a'], array_column($this->confirmed, 'id'));
        self::assertEqualsCanonicalizing([1, 3], array_keys($this->sidecars[0]->finished), 'Every stream must be half-closed');
        self::assertLessThan(2, (hrtime(true) - $began) / 1e9);
    }

    public function testEventsOfOneTopicProceedTogetherUpToTheConcurrency(): void
    {
        $running = 0;
        $most = 0;
        $app = $this->app(new Subscription('pubsub', 'orders'), static function () use (&$running, &$most): void {
            $most = max($most, ++$running);
            Concurrent::delay(0.02);
            $running--;
        });
        $this->receive($app, ['orders' => array_map(self::event(...), ['a', 'b', 'c', 'd', 'e'])], stopAfter: 5, concurrency: 2);

        self::assertSame(2, $most);
    }

    public function testARejectedSubscriptionEndsTheWorker(): void
    {
        $rejecting = static fn(): GrpcServer => new GrpcServer(static fn(GrpcServer $server, int $stream) => $server->end(
            $stream,
            3,
            'pubsub is not found',
        ));

        $this->expectException(GrpcException::class);
        $this->expectExceptionMessage('pubsub is not found');
        $this->receive($this->app(new Subscription('pubsub', 'orders')), [], before: array_map($rejecting, range(1, 5)));
    }

    public function testADispatchingWorkerPassesEventsToTheWebServer(): void
    {
        $seen = (string) tempnam(sys_get_temp_dir(), 'topic');
        $server = WebServer::start(__DIR__ . '/../Fixtures/topic-app.php', ['APP_API_TOKEN' => 'secret', 'SEEN' => $seen]);
        putenv('APP_API_TOKEN=secret');
        try {
            $this->receive(new RemoteApp("{$server->url}/", 5.0), ['orders' => [
                self::event('a'),
                self::event('fail'),
            ]], stopAfter: 2);
            self::assertSame("cli-server a\ncli-server fail\n", file_get_contents($seen));
        } finally {
            $server->stop();
            unlink($seen);
        }

        self::assertSame([0, 1], array_column($this->confirmed, 'status'));
    }

    public function testTheConcurrencyMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TopicWorker::inProcess(new DaprAppBuilder()->build(), concurrency: 0);
    }

    private function app(Subscription $subscription, ?Closure $handler = null): RequestHandlerInterface
    {
        return new DaprAppBuilder()->logger(new NullLogger())->topic($subscription, $handler ?? function (TopicEvent $event): void {
            $this->events[] = $event;
        })->build();
    }

    /**
     * @param array<string, list<array<string, mixed>>> $events by topic
     * @param list<GrpcServer> $before sidecars that the worker meets first
     */
    private function receive(
        RequestHandlerInterface $app,
        array $events,
        ?int $stopAfter = null,
        int $concurrency = 1,
        array $before = [],
        float $closingTime = 5.0,
    ): void {
        $this->sidecars = [...$before, $this->sidecar($events, $stopAfter)];
        $next = 0;
        $this->worker = new StreamWorker(
            'topic',
            function () use (&$next): Channel {
                return new Channel($this->sidecars[$next++]->client);
            },
            new TopicStreams($app, $concurrency, new NullLogger(), $closingTime),
            new NullLogger(),
            firstDelayMs: 2,
        );
        $this->worker->run();
    }

    /**
     * @param array<string, list<array<string, mixed>>> $events
     */
    private function sidecar(array $events, ?int $stopAfter): GrpcServer
    {
        $path = '/dapr.proto.runtime.v1.Dapr/SubscribeTopicEventsAlpha1';

        return new GrpcServer(function (GrpcServer $server, int $stream, string $called, string $bytes) use (
            $events,
            $stopAfter,
            $path,
        ): void {
            self::assertSame($path, $called);
            $codec = new Codec();
            $message = $codec->decode('SubscribeTopicEventsRequestAlpha1', $bytes);
            if (array_key_exists('initial_request', $message)) {
                $this->subscriptions[$stream] = $message['initial_request'];
                $send = static fn(array $response): string => $codec->encode('SubscribeTopicEventsResponseAlpha1', $response);
                $server->respond($stream, $send(['initial_response' => []]), ...array_map(
                    static fn(array $event): string => $send(['event_message' => [
                        ...$event,
                        'topic' => $message['initial_request']['topic'],
                    ]]),
                    $events[$message['initial_request']['topic']] ?? [],
                ));

                return;
            }
            $this->confirmed[] = [
                'topic' => $this->subscriptions[$stream]['topic'],
                'id' => $message['event_processed']['id'],
                'status' => $message['event_processed']['status']['status'],
            ];
            if (count($this->confirmed) === $stopAfter) {
                $this->worker?->stop();
            }
        }, onFinish: static fn(GrpcServer $server, int $stream) => $server->end($stream, 2, 'EOF'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function event(string $id): array
    {
        return [
            'id' => $id,
            'source' => 'shop',
            'type' => 'order.placed',
            'spec_version' => '1.0',
            'data_content_type' => 'application/json',
            'data' => '{"n":1}',
            'pubsub_name' => 'pubsub',
            'path' => '/',
        ];
    }
}
