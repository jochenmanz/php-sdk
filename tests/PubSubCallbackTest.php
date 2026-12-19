<?php

declare(strict_types=1);

use Dapr\AppCallback\AppCallbacks;
use Dapr\AppCallback\CallbackRoute;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\HandlerResolver;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\Exceptions\Http\MalformedRequest;
use Dapr\Exceptions\Http\NotFound;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\Subscription;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;

final class RecordingTopicHandler implements TopicHandler
{
    /** @var list<TopicEvent> */
    public array $events = [];

    /**
     * @param (Closure(TopicEvent): ?DeliveryStatus)|null $behaviour
     */
    public function __construct(
        private readonly ?Closure $behaviour = null,
    ) {}

    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $this->events[] = $event;

        return $this->behaviour === null ? null : ($this->behaviour)($event);
    }
}

final class TopicLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<string, mixed>}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }

    /**
     * @return list<array{string, string, array<string, mixed>}>
     */
    public function errors(): array
    {
        return array_values(array_filter($this->records, static fn(array $r): bool => $r[0] === 'error'));
    }
}

/**
 * Drives the pub/sub callbacks with PSR-7 requests shaped like Dapr 1.19 deliveries.
 */
class PubSubCallbackTest extends TestCase
{
    private TopicLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->logger = new TopicLogger();
    }

    // Discovery

    public function testDiscoveryListsHandledAndDeclarationOnlySubscriptionsInTheDaprShape(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('orderpubsub', 'orders'), new RecordingTopicHandler());
            $b->topic(
                new Subscription(
                    'orderpubsub',
                    'refunds',
                    '/refunds',
                    metadata: ['rawPayload' => 'true'],
                    deadLetterTopic: 'refunds-dead',
                    bulkSubscribe: new BulkSubscribe(true, maxMessagesCount: 50, maxAwaitDurationMs: 1000),
                ),
                static fn(TopicEvent $event): ?DeliveryStatus => null,
            );
            $b->topic(new Subscription('other', 'audit', '/audit'));
        });

        $response = $handler->handle($this->request('GET', '/dapr/subscribe'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            [
                ['pubsubname' => 'orderpubsub', 'topic' => 'orders', 'route' => '/dapr/pubsub/orderpubsub/orders'],
                [
                    'pubsubname' => 'orderpubsub',
                    'topic' => 'refunds',
                    'route' => '/refunds',
                    'metadata' => ['rawPayload' => 'true'],
                    'deadLetterTopic' => 'refunds-dead',
                    'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 50, 'maxAwaitDurationMs' => 1000],
                ],
                ['pubsubname' => 'other', 'topic' => 'audit', 'route' => '/audit'],
            ],
            $this->json($response),
        );
    }

    public function testRoutingRulesAreDiscoveredAndEveryPathReachesTheHandler(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(
                new Subscription('ps', 'orders', '/orders', rules: [
                    new \Dapr\PubSub\RoutingRule('event.type == "order.created"', '/orders/created'),
                    new \Dapr\PubSub\RoutingRule('event.type == "order.paid"', '/orders/paid'),
                ]),
                $topic,
            );
        });

        self::assertSame(
            [[
                'pubsubname' => 'ps',
                'topic' => 'orders',
                'routes' => [
                    'rules' => [
                        ['match' => 'event.type == "order.created"', 'path' => '/orders/created'],
                        ['match' => 'event.type == "order.paid"', 'path' => '/orders/paid'],
                    ],
                    'default' => '/orders',
                ],
            ]],
            $this->json($handler->handle($this->request('GET', '/dapr/subscribe'))),
        );
        foreach (['/orders', '/orders/created', '/orders/paid'] as $path) {
            self::assertSame(200, $handler->handle($this->request('POST', $path, self::cloudEvent()))->getStatusCode());
        }
        self::assertCount(3, $topic->events);
    }

    public function testDiscoveryOmitsOptionalKeysThatAreUnset(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('ps', 'bulk', '/bulk', bulkSubscribe: new BulkSubscribe()));
        });

        $discovered = $this->json($handler->handle($this->request('GET', '/dapr/subscribe')));

        self::assertSame(['pubsubname', 'topic', 'route', 'bulkSubscribe'], array_keys($discovered[0]));
        self::assertSame(['enabled' => true], $discovered[0]['bulkSubscribe']);
    }

    public function testDiscoveryWithoutSubscriptionsIsAnEmptyList(): void
    {
        $response = $this->handler()->handle($this->request('GET', '/dapr/subscribe'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('[]', (string) $response->getBody());
    }

    public function testPubSubConfigurationSubscriptionsAreDeclarationOnly(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->pubSubConfiguration(new PubSubConfiguration('ps', [new Subscription('ps', 'declared', '/declared')]));
        });

        $discovered = $this->json($handler->handle($this->request('GET', '/dapr/subscribe')));

        self::assertSame([['pubsubname' => 'ps', 'topic' => 'declared', 'route' => '/declared']], $discovered);
        self::assertSame(404, $handler->handle($this->request('POST', '/declared', '{}'))->getStatusCode());
    }

    public function testDiscoveryIsFixedWhenTheHandlerIsBuilt(): void
    {
        $callbacks = new AppCallbacks();
        $callbacks->topic(new Subscription('ps', 'first', '/first'));
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->callbacks($callbacks));

        $callbacks->topic(new Subscription('ps', 'late', '/late'), new RecordingTopicHandler());

        self::assertCount(1, $this->json($handler->handle($this->request('GET', '/dapr/subscribe'))));
        self::assertSame(404, $handler->handle($this->request('POST', '/late', '{}'))->getStatusCode());
    }

    public function testDeclarationOnlyDeliveryFallsThroughToTheFallback(): void
    {
        $handler = $this->handler(function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('ps', 'declared', '/declared'));
            $b->fallback($this->fallback(202, 'the app serves it'));
        });

        $response = $handler->handle($this->request('POST', '/declared', self::cloudEvent()));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('the app serves it', (string) $response->getBody());
    }

    public function testATopicRouteAndAnAppRouteMayShareAPathWithDifferentMethods(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 'orders', '/orders'), $topic);
            $b->fallback($this->fallback(200, 'list of orders'));
        });

        $list = $handler->handle($this->request('GET', '/orders'));
        $delivery = $handler->handle($this->request('POST', '/orders', self::cloudEvent()));

        self::assertSame('list of orders', (string) $list->getBody());
        self::assertSame('{"status":"SUCCESS"}', (string) $delivery->getBody());
        self::assertCount(1, $topic->events);
    }

    public function testRoutesIncludeDiscoveryAndHandledTopicRoutesOnly(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('ps', 'handled', '/handled'), new RecordingTopicHandler());
            $b->topic(new Subscription('ps', 'declared', '/declared'));
        });

        $described = array_map(
            static fn(CallbackRoute $r): string => implode('|', $r->methods) . ' ' . $r->path,
            $handler->routes(),
        );

        self::assertContains('GET /dapr/subscribe', $described);
        self::assertContains('POST /handled', $described);
        self::assertNotContains('POST /declared', $described);
    }

    // Registration errors

    public function testTwoHandlersOnTheSameRouteThrowWhenTheHandlerIsBuilt(): void
    {
        $builder = new DaprAppBuilder()
            ->topic(new Subscription('ps', 'a', '/shared'), new RecordingTopicHandler())
            ->topic(new Subscription('ps', 'b', '/shared'), new RecordingTopicHandler());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/shared');

        $builder->build();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedPaths(): iterable
    {
        yield 'config' => ['/dapr/config'];
        yield 'discovery' => ['/dapr/subscribe'];
        yield 'health' => ['/healthz'];
        yield 'actors' => ['/actors/T/1'];
        yield 'jobs' => ['/job/nightly'];
    }

    #[DataProvider('reservedPaths')]
    public function testATopicRouteOnAReservedPathThrowsWhenTheHandlerIsBuilt(string $path): void
    {
        $builder = new DaprAppBuilder()->topic(new Subscription('ps', 'a', $path), new RecordingTopicHandler());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');

        $builder->build();
    }

    public function testADeclarationOnlySubscriptionMayUseAnyRoute(): void
    {
        $handler = new DaprAppBuilder()->topic(new Subscription('ps', 'a', '/healthz'))->build();

        self::assertSame(200, $handler->handle($this->request('GET', '/healthz'))->getStatusCode());
    }

    // Single delivery

    public function testSingleDeliveryCallsTheHandlerAndAnswersSuccessForNull(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('orderpubsub', 'orders'), $topic));

        $response = $handler->handle($this->request(
            'POST',
            '/dapr/pubsub/orderpubsub/orders',
            self::cloudEvent(),
            ['Content-Type' => 'application/cloudevents+json'],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"status":"SUCCESS"}', (string) $response->getBody());
        self::assertCount(1, $topic->events);
    }

    public function testTheHandlerReceivesTheDecodedEventWithItsSubscriptionAndHeaders(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('orderpubsub', 'orders'), $topic));

        $handler->handle($this->request(
            'POST',
            '/dapr/pubsub/orderpubsub/orders',
            self::cloudEvent(),
            [
                'Content-Type' => 'application/cloudevents+json',
                'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
                'dapr-api-token' => 's3cret',
            ],
        ));

        $event = $topic->events[0];
        self::assertSame('orderpubsub', $event->pubsubName);
        self::assertSame('orders', $event->topic);
        self::assertNull($event->entryId);
        self::assertSame('b7b5c0de', $event->event->id);
        self::assertSame('orders-app', $event->event->source);
        self::assertSame(['orderId' => 42], $event->event->data);
        self::assertSame('2026-11-10T09:15:30', $event->event->time?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'));
        self::assertSame('application/cloudevents+json', $event->metadata['Content-Type']);
        self::assertSame('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', $event->metadata['traceparent']);
        self::assertArrayNotHasKey('dapr-api-token', $event->metadata, 'the sidecar token is not handed to app code');
    }

    public function testRawPayloadDeliveryArrivesAsDecodedData(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('ps', 'raw', '/raw'), $topic));
        $body = json_encode([
            'specversion' => '1.0',
            'id' => 'raw-1',
            'source' => 'orders-app',
            'type' => 'com.dapr.event.sent',
            'datacontenttype' => 'text/plain',
            'data_base64' => base64_encode('plain text'),
            'topic' => 'raw',
            'pubsubname' => 'ps',
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        ], JSON_THROW_ON_ERROR);

        $response = $handler->handle($this->request('POST', '/raw', $body));

        self::assertSame('{"status":"SUCCESS"}', (string) $response->getBody());
        self::assertSame('plain text', $topic->events[0]->event->data);
        self::assertSame('text/plain', $topic->events[0]->event->data_content_type);
    }

    public function testAnExplicitRetryOrDropIsReturnedAsTheHandlerGaveIt(): void
    {
        $status = DeliveryStatus::SUCCESS;
        $handler = $this->handler(static function (DaprAppBuilder $b) use (&$status): void {
            $b->topic(
                new Subscription('ps', 't', '/t'),
                static function (TopicEvent $event) use (&$status): DeliveryStatus {
                    return $status;
                },
            );
        });

        foreach ([DeliveryStatus::RETRY, DeliveryStatus::DROP, DeliveryStatus::SUCCESS] as $status) {
            $response = $handler->handle($this->request('POST', '/t', self::cloudEvent()));

            self::assertSame(200, $response->getStatusCode(), $status->value);
            self::assertSame(['status' => $status->value], $this->json($response));
        }
    }

    public function testAThrowingHandlerAnswers500WithoutLeakingInternalsAndTheHandlerKeepsServing(): void
    {
        $calls = 0;
        $thrown = new RuntimeException('database is down');
        $topic = new RecordingTopicHandler(static function () use (&$calls, $thrown): ?DeliveryStatus {
            if (++$calls === 1) {
                throw $thrown;
            }

            return DeliveryStatus::DROP;
        });
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('ps', 't', '/t'), $topic));

        $failed = $handler->handle($this->request('POST', '/t', self::cloudEvent()));
        $next = $handler->handle($this->request('POST', '/t', self::cloudEvent()));

        self::assertSame(500, $failed->getStatusCode());
        self::assertSame(
            ['errorCode' => 'ERR_CALLBACK_FAILED', 'message' => 'Callback failed'],
            $this->json($failed),
        );
        self::assertStringNotContainsString('.php', (string) $failed->getBody());
        $errors = $this->logger->errors();
        self::assertCount(1, $errors);
        self::assertSame($thrown, $errors[0][2]['exception'], 'the log carries the handler\'s own exception');
        self::assertSame('{"status":"DROP"}', (string) $next->getBody());
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function exceptionsWithAnotherStatusMeaning(): iterable
    {
        yield 'not found' => [new NotFound('gone')];
        yield 'malformed' => [new MalformedRequest('bad')];
    }

    #[DataProvider('exceptionsWithAnotherStatusMeaning')]
    public function testAHandlerExceptionIsAlwaysA500EvenWhenItsTypeMapsToAnotherStatusElsewhere(Throwable $exception): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(
            new Subscription('ps', 't', '/t'),
            static function () use ($exception): never {
                throw $exception;
            },
        ));

        $response = $handler->handle($this->request('POST', '/t', self::cloudEvent()));

        self::assertSame(500, $response->getStatusCode(), '404 would make Dapr drop the message');
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
        self::assertCount(1, $this->logger->errors());
        self::assertSame($exception, $this->logger->errors()[0][2]['exception']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function undecodableDeliveries(): iterable
    {
        yield 'not json' => ['{not json'];
        yield 'empty body' => [''];
        yield 'json string' => ['"hello"'];
        yield 'json list' => ['[1,2]'];
        yield 'plain object' => ['{"orderId":42}'];
        yield 'wrong specversion' => ['{"specversion":"0.3","id":"a","source":"s","type":"t"}'];
        yield 'no id' => ['{"specversion":"1.0","source":"s","type":"t"}'];
        yield 'bad base64' => ['{"specversion":"1.0","id":"a","source":"s","type":"t","data_base64":"***"}'];
    }

    #[DataProvider('undecodableDeliveries')]
    public function testAnUndecodableBodyIsDroppedWithAnErrorLogAndNeverReachesTheHandler(string $body): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('ps', 't', '/t'), $topic));

        $response = $handler->handle($this->request('POST', '/t', $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"DROP"}', (string) $response->getBody());
        self::assertSame([], $topic->events);
        self::assertCount(1, $this->logger->errors());
    }

    public function testAStringHandlerIsResolvedLazilyOnFirstDeliveryAndReused(): void
    {
        $topic = new RecordingTopicHandler();
        $resolver = new class($topic) implements HandlerResolver {
            /** @var list<string> */
            public array $resolved = [];

            public function __construct(
                private readonly object $handler,
            ) {}

            #[\Override]
            public function resolve(string $id): object
            {
                $this->resolved[] = $id;

                return $this->handler;
            }
        };
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($resolver): void {
            $b->handlerResolver($resolver)->topic(new Subscription('ps', 't', '/t'), 'app.orders');
        });

        self::assertSame([], $resolver->resolved, 'nothing is resolved while building');

        $handler->handle($this->request('POST', '/t', self::cloudEvent()));
        $handler->handle($this->request('POST', '/t', self::cloudEvent()));

        self::assertSame(['app.orders'], $resolver->resolved);
        self::assertCount(2, $topic->events);
    }

    public function testAHandlerThatCannotBeResolvedAnswers500(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('ps', 't', '/t'), stdClass::class);
        });

        $response = $handler->handle($this->request('POST', '/t', self::cloudEvent()));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('ERR_CALLBACK_FAILED', $this->json($response)['errorCode']);
    }

    public function testAHandlerReturningSomethingElseThanAStatusAnswers500(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('ps', 't', '/t'), static fn(TopicEvent $event): string => 'RETRY');
        });

        $response = $handler->handle($this->request('POST', '/t', self::cloudEvent()));

        self::assertSame(500, $response->getStatusCode());
    }

    public function testABulkEnabledRouteExpectsABulkEnvelopeAndAPlainRouteDoesNot(): void
    {
        $bulk = new RecordingTopicHandler();
        $single = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($bulk, $single): void {
            $b->topic(new Subscription('ps', 'bulk', '/bulk', bulkSubscribe: new BulkSubscribe()), $bulk);
            $b->topic(new Subscription('ps', 'single', '/single', bulkSubscribe: new BulkSubscribe(false)), $single);
        });

        $envelopeOnPlain = $handler->handle($this->request('POST', '/single', self::bulkEnvelope([
            ['entryId' => 'e1', 'event' => self::cloudEventData()],
        ])));
        $eventOnBulk = $handler->handle($this->request('POST', '/bulk', self::cloudEvent()));

        self::assertSame('{"status":"DROP"}', (string) $envelopeOnPlain->getBody());
        self::assertSame([], $single->events);
        self::assertSame(400, $eventOnBulk->getStatusCode());
        self::assertSame([], $bulk->events);
    }

    // Bulk delivery

    /**
     * The task handling a bulk delivery loses a race while its first entry waits: the cancellation ends the delivery,
     * so no later entry is handled and no answer reports the cancelled entry as a failure to retry.
     */
    public function testACancelledBulkDeliveryHandlesNoFurtherEntry(): void
    {
        $topic = new RecordingTopicHandler(static function (TopicEvent $event): ?DeliveryStatus {
            if ($event->entryId === 'e1') {
                \Dapr\Concurrency\Concurrent::delay(0.05);
            }

            return null;
        });
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 'orders', '/orders-bulk', bulkSubscribe: new BulkSubscribe()), $topic);
        });
        $request = $this->request('POST', '/orders-bulk', self::bulkEnvelope([
            ['entryId' => 'e1', 'event' => self::cloudEventData()],
            ['entryId' => 'e2', 'event' => self::cloudEventData()],
        ]));

        $winner = \Dapr\Concurrency\Concurrent::race(
            static fn(): ResponseInterface => $handler->handle($request),
            static fn(): string => 'first',
        );

        self::assertSame('first', $winner);
        self::assertSame(['e1'], array_map(static fn(TopicEvent $event): ?string => $event->entryId, $topic->events));
    }

    public function testBulkDeliveryCallsTheHandlerOncePerEntryAndAnswersEveryEntryId(): void
    {
        $topic = new RecordingTopicHandler(static fn(TopicEvent $event): ?DeliveryStatus => match ($event->entryId) {
            'e2' => DeliveryStatus::DROP,
            'e3' => throw new RuntimeException('entry failed'),
            'e5' => DeliveryStatus::RETRY,
            default => null,
        });
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('orderpubsub', 'orders', '/orders-bulk', bulkSubscribe: new BulkSubscribe()), $topic);
        });
        $body = self::bulkEnvelope([
            [
                'entryId' => 'e1',
                'event' => self::cloudEventData(),
                'contentType' => 'application/cloudevents+json',
                'metadata' => ['priority' => 'high'],
            ],
            ['entryId' => 'e2', 'event' => self::cloudEventData(), 'metadata' => []],
            ['entryId' => 'e3', 'event' => self::cloudEventData()],
            ['entryId' => 'e4', 'event' => self::rawCloudEventData()],
            ['entryId' => 'e5', 'event' => self::cloudEventData()],
        ]);

        $response = $handler->handle($this->request('POST', '/orders-bulk', $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            [
                'statuses' => [
                    ['entryId' => 'e1', 'status' => 'SUCCESS'],
                    ['entryId' => 'e2', 'status' => 'DROP'],
                    ['entryId' => 'e3', 'status' => 'RETRY'],
                    ['entryId' => 'e4', 'status' => 'SUCCESS'],
                    ['entryId' => 'e5', 'status' => 'RETRY'],
                ],
            ],
            $this->json($response),
        );
        self::assertSame(['e1', 'e2', 'e3', 'e4', 'e5'], array_map(
            static fn(TopicEvent $event): ?string => $event->entryId,
            $topic->events,
        ));
        self::assertSame('plain text', $topic->events[3]->event->data);
        self::assertSame('orderpubsub', $topic->events[0]->pubsubName);
        self::assertSame('orders', $topic->events[0]->topic);
        self::assertSame('high', $topic->events[0]->metadata['priority']);
        self::assertCount(1, $this->logger->errors(), 'only the throwing entry is an error');
        self::assertInstanceOf(RuntimeException::class, $this->logger->errors()[0][2]['exception']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rawPayloadValues(): iterable
    {
        foreach (['true', 'True', 'TRUE', '1', 't', 'T'] as $value) {
            yield "rawPayload={$value}" => [$value];
        }
    }

    /**
     * A raw entry as the 1.19 sidecar sends it: the payload bytes base64-encoded into `event`. The fixtures are
     * written out so a symmetric encode/decode mistake cannot hide.
     */
    #[DataProvider('rawPayloadValues')]
    public function testRawBulkEntriesAreBase64DecodedIntoTheEventData(string $rawPayload): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic, $rawPayload): void {
            $b->topic(
                new Subscription('ps', 'raw', '/raw', ['rawPayload' => $rawPayload], bulkSubscribe: new BulkSubscribe()),
                $topic,
            );
        });
        $body = self::bulkEnvelope([
            ['entryId' => 'text', 'event' => 'aGVsbG8=', 'contentType' => 'text/plain', 'metadata' => []],
            ['entryId' => 'json', 'event' => 'eyJvcmRlcklkIjo3fQ==', 'contentType' => 'application/json', 'metadata' => []],
            ['entryId' => 'octet', 'event' => 'AP8Q', 'metadata' => []],
            ['entryId' => 'empty', 'event' => '', 'contentType' => 'text/plain', 'metadata' => []],
        ]);

        $response = $handler->handle($this->request('POST', '/raw', $body));

        self::assertSame(
            [
                'statuses' => [
                    ['entryId' => 'text', 'status' => 'SUCCESS'],
                    ['entryId' => 'json', 'status' => 'SUCCESS'],
                    ['entryId' => 'octet', 'status' => 'SUCCESS'],
                    ['entryId' => 'empty', 'status' => 'SUCCESS'],
                ],
            ],
            $this->json($response),
        );
        [$text, $json, $octet, $empty] = array_map(static fn(TopicEvent $e) => $e->event, $topic->events);
        self::assertSame('hello', $text->data, 'the handler gets the payload, not its base64 form');
        self::assertSame('text/plain', $text->data_content_type);
        self::assertSame('{"orderId":7}', $json->data, 'a JSON payload stays a string, as in a single raw delivery');
        self::assertSame('application/json', $json->data_content_type);
        self::assertSame("\x00\xff\x10", $octet->data, 'binary bytes survive');
        self::assertSame('application/octet-stream', $octet->data_content_type, 'the sidecar default when unset');
        self::assertSame('', $empty->data);
        self::assertSame(['text', 'json', 'octet', 'empty'], array_map(static fn($e): string => $e->id, [$text, $json, $octet, $empty]));
        self::assertSame('dapr', $text->source);
        self::assertSame([], $this->logger->errors());
    }

    public function testRawBulkPayloadsThatHoldCloudEventAttributesStayPayloads(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(
                new Subscription('ps', 'raw', '/raw', ['rawPayload' => 'true'], bulkSubscribe: new BulkSubscribe()),
                $topic,
            );
        });
        $notACloudEvent = '{"specversion":"2","orderId":7}';
        $lookalike = '{"specversion":"1.0","id":"inner","source":"inner-src","type":"inner.type","data":"x"}';
        $body = self::bulkEnvelope([
            ['entryId' => 'r1', 'event' => base64_encode($notACloudEvent), 'contentType' => 'application/json'],
            ['entryId' => 'r2', 'event' => base64_encode($lookalike), 'contentType' => 'application/json'],
        ]);

        $response = $handler->handle($this->request('POST', '/raw', $body));

        self::assertSame(
            ['statuses' => [['entryId' => 'r1', 'status' => 'SUCCESS'], ['entryId' => 'r2', 'status' => 'SUCCESS']]],
            $this->json($response),
        );
        self::assertSame($notACloudEvent, $topic->events[0]->event->data);
        self::assertSame($lookalike, $topic->events[1]->event->data, 'the payload is not unwrapped');
        self::assertSame('r2', $topic->events[1]->event->id);
        self::assertSame('dapr', $topic->events[1]->event->source);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notBase64Events(): iterable
    {
        yield 'not base64' => ['not base64!!'];
        yield 'url-safe alphabet' => ['_-8='];
        yield 'a json object' => [['orderId' => 7]];
        yield 'a number' => [7];
        yield 'null' => [null];
    }

    #[DataProvider('notBase64Events')]
    public function testARawBulkEntryThatIsNotABase64StringIsDroppedWhileTheOthersAreDelivered(mixed $event): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(
                new Subscription('ps', 'raw', '/raw', ['rawPayload' => 'true'], bulkSubscribe: new BulkSubscribe()),
                $topic,
            );
        });
        $body = self::bulkEnvelope([
            ['entryId' => 'good1', 'event' => 'aGVsbG8='],
            ['entryId' => 'bad', 'event' => $event],
            ['entryId' => 'good2', 'event' => 'aGVsbG8='],
        ]);

        $response = $handler->handle($this->request('POST', '/raw', $body));

        self::assertSame(
            [
                'statuses' => [
                    ['entryId' => 'good1', 'status' => 'SUCCESS'],
                    ['entryId' => 'bad', 'status' => 'DROP'],
                    ['entryId' => 'good2', 'status' => 'SUCCESS'],
                ],
            ],
            $this->json($response),
        );
        self::assertSame(['good1', 'good2'], array_map(static fn(TopicEvent $e): ?string => $e->entryId, $topic->events));
        self::assertCount(1, $this->logger->errors());
    }

    /**
     * Dapr reads exactly the `rawPayload` key and parses its value as a Go boolean; anything else is a CloudEvent
     * subscription, so a base64 string there is not an event.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function notRawPayloadMetadata(): iterable
    {
        yield 'false' => [['rawPayload' => 'false']];
        yield 'empty' => [['rawPayload' => '']];
        yield 'not a Go boolean' => [['rawPayload' => 'yes']];
        yield 'another key case' => [['rawpayload' => 'true']];
        yield 'unrelated key' => [['rawPayloadEnabled' => 'true']];
    }

    /**
     * @param array<string, string> $metadata
     */
    #[DataProvider('notRawPayloadMetadata')]
    public function testASubscriptionWithoutRawPayloadMetadataExpectsCloudEventObjects(array $metadata): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic, $metadata): void {
            $b->topic(new Subscription('ps', 't', '/t', $metadata, bulkSubscribe: new BulkSubscribe()), $topic);
        });
        $body = self::bulkEnvelope([
            ['entryId' => 'e1', 'event' => 'aGVsbG8='],
            ['entryId' => 'e2', 'event' => ['specversion' => '2', 'orderId' => 7]],
            ['entryId' => 'e3', 'event' => ['orderId' => 7]],
            ['entryId' => 'e4', 'event' => self::cloudEventData()],
        ]);

        $response = $handler->handle($this->request('POST', '/t', $body));

        self::assertSame(
            [
                'statuses' => [
                    ['entryId' => 'e1', 'status' => 'DROP'],
                    ['entryId' => 'e2', 'status' => 'DROP'],
                    ['entryId' => 'e3', 'status' => 'DROP'],
                    ['entryId' => 'e4', 'status' => 'SUCCESS'],
                ],
            ],
            $this->json($response),
        );
        self::assertSame('b7b5c0de', $topic->events[0]->event->id);
    }

    public function testBulkEntryMetadataOverridesARequestHeaderWithTheSameKey(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 't', '/t', bulkSubscribe: new BulkSubscribe()), $topic);
        });
        $body = self::bulkEnvelope([
            ['entryId' => 'e1', 'event' => self::cloudEventData(), 'metadata' => ['X-Priority' => 'high']],
            ['entryId' => 'e2', 'event' => self::cloudEventData()],
        ]);

        $handler->handle($this->request('POST', '/t', $body, ['X-Priority' => 'low', 'X-Tenant' => 'acme']));

        self::assertSame('high', $topic->events[0]->metadata['X-Priority'], 'the entry wins over the header');
        self::assertSame('acme', $topic->events[0]->metadata['X-Tenant'], 'other headers are kept');
        self::assertSame('low', $topic->events[1]->metadata['X-Priority'], 'an entry without metadata sees the header');
    }

    public function testASingleRawDeliveryKeepsPayloadJsonThatLooksLikeACloudEvent(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 'raw', '/raw', ['rawPayload' => 'true']), $topic);
        });
        $payload = '{"specversion":"2","orderId":7}';
        $body = json_encode([
            'specversion' => '1.0',
            'id' => 'raw-1',
            'source' => 'orders-app',
            'type' => 'com.dapr.event.sent',
            'datacontenttype' => 'application/json',
            'data_base64' => base64_encode($payload),
        ], JSON_THROW_ON_ERROR);

        $response = $handler->handle($this->request('POST', '/raw', $body));

        self::assertSame('{"status":"SUCCESS"}', (string) $response->getBody());
        self::assertSame($payload, $topic->events[0]->event->data);
        self::assertSame('raw-1', $topic->events[0]->event->id);
    }

    public function testAnUndecodableBulkEntryIsDroppedWhileTheOthersAreDelivered(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 't', '/t', bulkSubscribe: new BulkSubscribe()), $topic);
        });
        $body = self::bulkEnvelope([
            ['entryId' => 'bad', 'event' => ['specversion' => '0.3', 'id' => 'x']],
            ['entryId' => 'good', 'event' => self::cloudEventData()],
        ]);

        $response = $handler->handle($this->request('POST', '/t', $body));

        self::assertSame(
            ['statuses' => [['entryId' => 'bad', 'status' => 'DROP'], ['entryId' => 'good', 'status' => 'SUCCESS']]],
            $this->json($response),
        );
        self::assertSame(['good'], array_map(static fn(TopicEvent $e): ?string => $e->entryId, $topic->events));
        self::assertCount(1, $this->logger->errors());
    }

    public function testAnEmptyBulkBatchAnswersAnEmptyStatusList(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(
                new Subscription('ps', 't', '/t', bulkSubscribe: new BulkSubscribe()),
                new RecordingTopicHandler(),
            );
        });

        $response = $handler->handle($this->request('POST', '/t', self::bulkEnvelope([])));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"statuses":[]}', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unanswerableBulkBodies(): iterable
    {
        yield 'not json' => ['{not json'];
        yield 'no entries' => ['{"id":"b","topic":"t"}'];
        yield 'entries is an object' => ['{"entries":{"entryId":"e1"}}'];
        yield 'entry without an id' => ['{"entries":[{"event":{}}]}'];
        yield 'entry that is not an object' => ['{"entries":["e1"]}'];
    }

    #[DataProvider('unanswerableBulkBodies')]
    public function testAnEnvelopeThatCannotBeAnsweredPerEntryIs400AndCallsNoHandler(string $body): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 't', '/t', bulkSubscribe: new BulkSubscribe()), $topic);
        });

        $response = $handler->handle($this->request('POST', '/t', $body));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('ERR_MALFORMED_REQUEST', $this->json($response)['errorCode']);
        self::assertSame([], $topic->events);
    }

    public function testNoEntryIsHandledWhenALaterEntryMakesTheEnvelopeUnanswerable(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 't', '/t', bulkSubscribe: new BulkSubscribe()), $topic);
        });
        $body = self::bulkEnvelope([
            ['entryId' => 'e1', 'event' => self::cloudEventData()],
            ['event' => self::cloudEventData()],
        ]);

        $response = $handler->handle($this->request('POST', '/t', $body));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $topic->events, 'the 400 redelivers the batch, so e1 must not have run');
    }

    public function testBulkDeliveryDoesNotLetOneRequestsFailureLeakIntoTheNext(): void
    {
        $fail = true;
        $topic = new RecordingTopicHandler(static function () use (&$fail): ?DeliveryStatus {
            if ($fail) {
                throw new RuntimeException('first batch failed');
            }

            return null;
        });
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 't', '/t', bulkSubscribe: new BulkSubscribe()), $topic);
        });
        $body = self::bulkEnvelope([['entryId' => 'e1', 'event' => self::cloudEventData()]]);

        $first = $handler->handle($this->request('POST', '/t', $body));
        $fail = false;
        $second = $handler->handle($this->request('POST', '/t', $body));

        self::assertSame('RETRY', $this->json($first)['statuses'][0]['status']);
        self::assertSame('SUCCESS', $this->json($second)['statuses'][0]['status']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyRequiredAttributes(): iterable
    {
        yield 'id' => ['id'];
        yield 'source' => ['source'];
        yield 'type' => ['type'];
    }

    #[DataProvider('emptyRequiredAttributes')]
    public function testEmptyRequiredAttributeDropsSingleDelivery(string $attribute): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 'single', '/single'), $topic);
            $b->topic(new Subscription('ps', 'bulk', '/bulk', bulkSubscribe: new BulkSubscribe()), $topic);
        });
        $event = self::cloudEventData();
        $event[$attribute] = '';

        $single = $handler->handle($this->request('POST', '/single', json_encode($event, JSON_THROW_ON_ERROR)));
        self::assertSame(200, $single->getStatusCode());
        self::assertSame(['status' => 'DROP'], $this->json($single));
        self::assertSame([], $topic->events);
    }

    #[DataProvider('emptyRequiredAttributes')]
    public function testEmptyRequiredAttributeDropsBulkDelivery(string $attribute): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 'bulk', '/bulk', bulkSubscribe: new BulkSubscribe()), $topic);
        });
        $event = self::cloudEventData();
        $event[$attribute] = '';
        $bulk = $handler->handle($this->request('POST', '/bulk', self::bulkEnvelope([
            ['entryId' => 'empty', 'event' => $event],
        ])));
        self::assertSame(200, $bulk->getStatusCode());
        self::assertSame(['statuses' => [['entryId' => 'empty', 'status' => 'DROP']]], $this->json($bulk));
        self::assertSame([], $topic->events);
    }

    // Fixtures

    /**
     * A CloudEvent as the Dapr 1.19 sidecar delivers it: extension fields and a nanosecond `time` included.
     *
     * @return array<string, mixed>
     */
    private static function cloudEventData(): array
    {
        return [
            'specversion' => '1.0',
            'id' => 'b7b5c0de',
            'source' => 'orders-app',
            'type' => 'com.dapr.event.sent',
            'datacontenttype' => 'application/json',
            'data' => ['orderId' => 42],
            'topic' => 'orders',
            'pubsubname' => 'orderpubsub',
            'traceid' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'tracestate' => '',
            'time' => '2026-11-10T09:15:30.123456789Z',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function rawCloudEventData(): array
    {
        return [
            'specversion' => '1.0',
            'id' => 'raw-1',
            'source' => 'orders-app',
            'type' => 'com.dapr.event.sent',
            'datacontenttype' => 'text/plain',
            'data_base64' => base64_encode('plain text'),
            'topic' => 'orders',
            'pubsubname' => 'orderpubsub',
        ];
    }

    private static function cloudEvent(): string
    {
        return json_encode(self::cloudEventData(), JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private static function bulkEnvelope(array $entries): string
    {
        return json_encode([
            'id' => 'bulk-1',
            'type' => 'com.dapr.event.sent',
            'topic' => 'orders',
            'pubsubname' => 'orderpubsub',
            'metadata' => [],
            'entries' => $entries,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param (callable(DaprAppBuilder): mixed)|null $configure
     */
    private function handler(?callable $configure = null): DaprAppHandler
    {
        $builder = new DaprAppBuilder()->logger($this->logger);
        if ($configure !== null) {
            $configure($builder);
        }

        return $builder->build();
    }

    private function fallback(int $status, string $body): RequestHandlerInterface
    {
        return new readonly class($status, $body) implements RequestHandlerInterface {
            public function __construct(
                private int $status,
                private string $body,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response($this->status, [], $this->body);
            }
        };
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $method, string $path, string $body = '', array $headers = []): ServerRequestInterface
    {
        return new ServerRequest($method, $path, $headers, $body);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
