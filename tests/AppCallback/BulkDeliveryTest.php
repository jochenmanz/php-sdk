<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\Concurrency\Concurrent;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class BulkDeliveryTest extends CallbackTestCase
{
    public function testEveryEntryIsHandledAndAnsweredOnItsOwn(): void
    {
        $topic = new RecordingTopicHandler(static fn(TopicEvent $event): ?DeliveryStatus => match ($event->entryId) {
            'dropped' => DeliveryStatus::Drop,
            'failed' => throw new RuntimeException('entry failed'),
            'retried' => DeliveryStatus::Retry,
            default => null,
        });

        $response = $this->bulk($topic)->handle($this->request('POST', '/t', self::bulkEnvelope([
            ['entryId' => 'done', 'event' => self::cloudEventData()],
            ['entryId' => 'dropped', 'event' => self::cloudEventData()],
            ['entryId' => 'failed', 'event' => self::cloudEventData()],
            ['entryId' => 'undecodable', 'event' => ['specversion' => '0.3', 'id' => 'x']],
            ['entryId' => 'retried', 'event' => self::cloudEventData()],
        ])));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['done' => 'SUCCESS', 'dropped' => 'DROP', 'failed' => 'RETRY', 'undecodable' => 'DROP', 'retried' => 'RETRY'],
            $this->statuses($response),
        );
        self::assertSame(['done', 'dropped', 'failed', 'retried'], array_column($topic->events, 'entryId'));
        self::assertSame(['ps', 't'], [$topic->events[0]->pubsubName, $topic->events[0]->topic]);
        self::assertCount(2, $this->logger->errors(), 'The failed and the undecodable entry');
    }

    public function testAnEmptyBatchAnswersAnEmptyList(): void
    {
        $response = $this->bulk(new RecordingTopicHandler())->handle($this->request('POST', '/t', self::bulkEnvelope([])));

        self::assertSame('{"statuses":[]}', (string) $response->getBody());
    }

    public function testMetadataOfAnEntryOverridesAHeader(): void
    {
        $topic = new RecordingTopicHandler();

        $this->bulk($topic)->handle($this->request('POST', '/t', self::bulkEnvelope([
            ['entryId' => 'e1', 'event' => self::cloudEventData(), 'metadata' => ['count' => 1, 'X-Priority' => 'high', 'X-Region' => 'west']],
            ['entryId' => 'e2', 'event' => self::cloudEventData()],
        ]), ['X-Priority' => 'low', 'X-Tenant' => 'acme']));

        self::assertEquals(
            ['X-Priority' => 'high', 'X-Tenant' => 'acme', 'X-Region' => 'west'],
            array_diff_key($topic->events[0]->metadata, ['Host' => 1]),
        );
        self::assertSame('low', $topic->events[1]->metadata['X-Priority']);
    }

    /** @return iterable<string, array{string}> */
    public static function unanswerableBodies(): iterable
    {
        yield 'not JSON' => ['{not json'];
        yield 'a single event' => [self::cloudEvent()];
        yield 'entries are an object' => ['{"entries":{"entryId":"e1"}}'];
        yield 'an entry is no object' => ['{"entries":["e1"]}'];
        yield 'a later entry has no ID' => [self::bulkEnvelope([
            ['entryId' => 'e1', 'event' => self::cloudEventData()],
            ['event' => self::cloudEventData()],
        ])];
    }

    #[DataProvider('unanswerableBodies')]
    public function testADeliveryThatCannotBeAnsweredPerEntryIsRefusedBeforeAnyEntryIsHandled(string $body): void
    {
        $topic = new RecordingTopicHandler();

        $response = $this->bulk($topic)->handle($this->request('POST', '/t', $body));

        self::assertSame(400, $response->getStatusCode(), 'Dapr then delivers the whole batch again');
        self::assertSame('ERR_MALFORMED_REQUEST', $this->json($response)['errorCode']);
        self::assertSame([], $topic->events);
    }

    /** @return iterable<string, array{string}> */
    public static function rawPayloadValues(): iterable
    {
        yield 'true' => ['true'];
        yield 'another boolean of Go' => ['1'];
    }

    /**
     * The entries are written out as Dapr 1.19 sends them, so that a mistake in encoding and decoding cannot hide.
     */
    #[DataProvider('rawPayloadValues')]
    public function testRawPayloadsAreDecodedFromBase64(string $rawPayload): void
    {
        $topic = new RecordingTopicHandler();

        $response = $this->bulk($topic, ['rawPayload' => $rawPayload])->handle($this->request('POST', '/t', self::bulkEnvelope([
            ['entryId' => 'text', 'event' => 'aGVsbG8=', 'contentType' => 'text/plain'],
            ['entryId' => 'json', 'event' => 'eyJzcGVjdmVyc2lvbiI6IjEuMCJ9', 'contentType' => 'application/json'],
            ['entryId' => 'no Base64', 'event' => 'not base64!!'],
            ['entryId' => 'no text', 'event' => ['orderId' => 7]],
            ['entryId' => 'bytes', 'event' => 'AP8Q'],
            ['entryId' => 'empty', 'event' => '', 'contentType' => 'text/plain'],
        ])));

        self::assertSame([
            'text' => 'SUCCESS',
            'json' => 'SUCCESS',
            'no Base64' => 'DROP',
            'no text' => 'DROP',
            'bytes' => 'SUCCESS',
            'empty' => 'SUCCESS',
        ], $this->statuses($response));
        self::assertSame([
            ['text', 'hello', 'text/plain'],
            ['json', '{"specversion":"1.0"}', 'application/json'],
            ['bytes', "\x00\xff\x10", 'application/octet-stream'],
            ['empty', '', 'text/plain'],
        ], array_map(static fn(TopicEvent $e): array => [$e->event->id, $e->event->data, $e->event->dataContentType], $topic->events));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function notRawPayloadMetadata(): iterable
    {
        yield 'false' => [['rawPayload' => 'false']];
        yield 'no boolean of Go' => [['rawPayload' => 'yes']];
        yield 'another case' => [['rawpayload' => 'true']];
    }

    /** @param array<string, string> $metadata */
    #[DataProvider('notRawPayloadMetadata')]
    public function testWhatDaprDoesNotReadAsRawPayloadIsACloudEvent(array $metadata): void
    {
        $topic = new RecordingTopicHandler();

        $response = $this->bulk($topic, $metadata)->handle($this->request('POST', '/t', self::bulkEnvelope([
            ['entryId' => 'raw', 'event' => 'aGVsbG8='],
            ['entryId' => 'event', 'event' => self::cloudEventData()],
        ])));

        self::assertSame(['raw' => 'DROP', 'event' => 'SUCCESS'], $this->statuses($response));
        self::assertSame(['orderId' => 42], $topic->events[0]->event->data);
    }

    public function testACancelledDeliveryHandlesNoFurtherEntry(): void
    {
        $topic = new RecordingTopicHandler(static function (): null {
            Concurrent::delay(0.05);

            return null;
        });
        $handler = $this->bulk($topic);
        $request = $this->request('POST', '/t', self::bulkEnvelope([
            ['entryId' => 'e1', 'event' => self::cloudEventData()],
            ['entryId' => 'e2', 'event' => self::cloudEventData()],
        ]));

        Concurrent::race(
            static fn(): ResponseInterface => $handler->handle($request),
            static fn(): string => 'first',
        );

        self::assertSame(['e1'], array_column($topic->events, 'entryId'));
    }

    /** @param array<string, string> $metadata */
    private function bulk(RecordingTopicHandler $topic, array $metadata = []): DaprAppHandler
    {
        return $this->handler(static fn(DaprAppBuilder $b) => $b->topic(
            new Subscription('ps', 't', '/t', $metadata, bulkSubscribe: new BulkSubscribe()),
            $topic,
        ));
    }

    /** @return array<string, string> entry ID => status */
    private function statuses(ResponseInterface $response): array
    {
        return array_column($this->json($response)['statuses'], 'status', 'entryId');
    }
}
