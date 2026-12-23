<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class BulkDeliveryTest extends TopicCallbackTestCase
{
    public function testABulkEnabledRouteExpectsABulkEnvelopeAndAPlainRouteDoesNot(): void
    {
        $bulk = new RecordingTopicHandler();
        $single = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($bulk, $single): void {
            $b->topic(new Subscription('ps', 'bulk', '/bulk', bulkSubscribe: new BulkSubscribe()), $bulk);
            $b->topic(new Subscription('ps', 'single', '/single'), $single);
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
            'e2' => DeliveryStatus::Drop,
            'e3' => throw new RuntimeException('entry failed'),
            'e5' => DeliveryStatus::Retry,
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
        self::assertCount(1, $this->logger->errors(), 'Only the throwing entry should be logged as an error');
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
        self::assertSame('hello', $text->data, 'Handler should receive decoded payload, not base64');
        self::assertSame('text/plain', $text->dataContentType);
        self::assertSame('{"orderId":7}', $json->data, 'JSON payload stays a string, matching single raw delivery');
        self::assertSame('application/json', $json->dataContentType);
        self::assertSame("\x00\xff\x10", $octet->data, 'Binary bytes should survive decoding');
        self::assertSame('application/octet-stream', $octet->dataContentType, 'Sidecar default when unset');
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
        self::assertSame($lookalike, $topic->events[1]->event->data, 'Payload must not be unwrapped');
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
        yield 'json object' => [['orderId' => 7]];
        yield 'number' => [7];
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

        self::assertSame('high', $topic->events[0]->metadata['X-Priority'], 'Entry metadata should override the header');
        self::assertSame('acme', $topic->events[0]->metadata['X-Tenant'], 'Other headers should be preserved');
        self::assertSame('low', $topic->events[1]->metadata['X-Priority'], 'Entry without metadata inherits the header');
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
        yield 'missing entries' => ['{"id":"b","topic":"t"}'];
        yield 'entries object' => ['{"entries":{"entryId":"e1"}}'];
        yield 'entry missing id' => ['{"entries":[{"event":{}}]}'];
        yield 'non-object entry' => ['{"entries":["e1"]}'];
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
        self::assertSame([], $topic->events, '400 redelivers the batch, so e1 must not have run');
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
}
