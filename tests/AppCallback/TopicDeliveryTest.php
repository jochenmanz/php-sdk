<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\TopicEvent;
use Dapr\Exceptions\Internal\MalformedRequest;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Throwable;

final class TopicDeliveryTest extends TopicCallbackTestCase
{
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
        self::assertArrayNotHasKey('dapr-api-token', $event->metadata, 'Sidecar API token must not reach app code');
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
        self::assertSame('text/plain', $topic->events[0]->event->dataContentType);
    }

    public function testAnExplicitRetryOrDropIsReturnedAsTheHandlerGaveIt(): void
    {
        $status = DeliveryStatus::Success;
        $handler = $this->handler(static function (DaprAppBuilder $b) use (&$status): void {
            $b->topic(
                new Subscription('ps', 't', '/t'),
                static function (TopicEvent $event) use (&$status): DeliveryStatus {
                    return $status;
                },
            );
        });

        foreach ([DeliveryStatus::Retry, DeliveryStatus::Drop, DeliveryStatus::Success] as $status) {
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

            return DeliveryStatus::Drop;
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
        self::assertSame($thrown, $errors[0][2]['exception'], 'Log record should include the handler exception');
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
        $resolver = new class($topic) implements ObjectFactory {
            /** @var list<string> */
            public array $resolved = [];

            public function __construct(
                private readonly object $handler,
            ) {}

            #[\Override]
            public function make(string $class, array $parameters = []): object
            {
                $this->resolved[] = $class;

                return $this->handler;
            }
        };
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($resolver): void {
            $b->objectFactory($resolver)->topic(new Subscription('ps', 't', '/t'), 'app.orders');
        });

        self::assertSame([], $resolver->resolved, 'Nothing should be resolved while building');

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
}
