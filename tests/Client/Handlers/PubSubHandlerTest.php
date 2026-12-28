<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\BulkPublishFailedEntry;
use Dapr\Client\DaprClient;
use Dapr\Exceptions\DaprException;
use Dapr\PubSub\CloudEvent;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PubSubHandlerTest extends TestCase
{
    #[TestWith(['application/octet-stream', "\x00\xFF", "\x00\xFF"], 'bytes')]
    #[TestWith(['text/plain', 'hello', 'hello'], 'text')]
    #[TestWith(['Application/JSON', 'hello', '"hello"'], 'JSON')]
    #[TestWith(['text/plain', ['a' => 1], '{"a":1}'], 'an array is always JSON')]
    public function testTheContentTypeDecidesWhetherTextIsEncoded(string $type, mixed $data, string $body): void
    {
        $transport = new MockTransport([new Response(204)]);
        DaprClient::over($transport)->pubsub->publish('pubsub', 'topic', $data, contentType: $type);

        $request = $transport->lastRequest();
        self::assertSame([$type, $body], [$request?->getHeaderLine('Content-Type'), (string) $request?->getBody()]);
    }

    public function testCloudEventsArePublishedWithTheirOwnContentType(): void
    {
        $transport = new MockTransport([new Response(204), new Response(204)]);
        $pubsub = DaprClient::over($transport)->pubsub;
        $attributes = ['id' => 'e', 'source' => 's', 'specversion' => '1.0', 'type' => 't', 'data' => 1];
        $event = CloudEvent::fromArray($attributes);

        $pubsub->publish('pubsub', 'topic', $event, contentType: 'text/plain');
        $single = $transport->lastRequest();
        self::assertSame('application/cloudevents+json', $single?->getHeaderLine('Content-Type'));
        self::assertSame($attributes, json_decode((string) $single->getBody(), true));

        $pubsub->publishBulk('pubsub', 'topic', [$event, ['event' => $event], ['event' => $event, 'contentType' => 'application/json']]);
        $entries = json_decode((string) $transport->lastRequest()?->getBody(), true);
        self::assertSame(
            ['application/cloudevents+json', 'application/cloudevents+json', 'application/json'],
            array_column($entries, 'contentType'),
        );
        self::assertSame([$attributes, $attributes, $attributes], array_column($entries, 'event'));
    }

    public function testAMessageThatOnlyLooksLikeAnEntryIsSentWhole(): void
    {
        $transport = new MockTransport([new Response(204)]);
        $message = ['event' => 'order.created', 'id' => 1, 'metadata' => ['warehouse' => 'west']];

        $response = DaprClient::over($transport)->pubsub->publishBulk('pubsub', 'topic', [$message, ['id' => 2]]);

        self::assertSame([], $response->failedMessages);
        $entries = json_decode((string) $transport->lastRequest()?->getBody(), true);
        self::assertSame([$message, ['id' => 2]], array_column($entries, 'event'));
        self::assertSame([[], []], array_column($entries, 'metadata'));
        self::assertCount(2, array_unique(array_filter(array_column($entries, 'entryId'))));
    }

    #[TestWith([200])]
    #[TestWith([500])]
    public function testMessagesThatFailedComeBackForARetry(int $status): void
    {
        $answer = '{"failedEntries":[{"entryId":"two","error":"Delivery failed"},{"entryId":"never-sent"}],"errorCode":"ERR"}';
        $pubsub = DaprClient::over(new MockTransport([new Response($status, [], $answer)]))->pubsub;

        $response = $pubsub->publishBulk('pubsub', 'topic', [
            ['entryId' => 'one', 'event' => 1],
            ['entryId' => 'two', 'event' => ['id' => 2]],
        ]);

        self::assertEquals([
            new BulkPublishFailedEntry('two', 'Delivery failed', [
                'entryId' => 'two',
                'event' => ['id' => 2],
                'contentType' => 'application/json',
                'metadata' => new \stdClass(),
            ]),
            new BulkPublishFailedEntry('never-sent', 'Unknown error', []),
        ], $response->failedMessages);
    }

    public function testAFailureThatDoesNotNameTheFailedMessagesIsThrown(): void
    {
        $answers = [
            'upstream unavailable',
            '{"error":"Internal error"}',
            '{"failedEntries":"x"}',
            '{"failedEntries":["x"]}',
            '{"failedEntries":[]}',
            '{"failedEntries":[{"entryId":[]}]}',
            '{"failedEntries":[{"entryId":"one","error":7}]}',
            '{"failedEntries":[{"entryId":"","error":"boom"}]}',
            '{"failedEntries":[{"entryId":"one","error":"boom"},{"error":"no id"}]}',
        ];
        foreach ($answers as $answer) {
            try {
                DaprClient::over(new MockTransport([new Response(503, [], $answer)]))
                    ->pubsub
                    ->publishBulk('pubsub', 'topic', [['entryId' => 'one', 'event' => 1]]);
                self::fail("Nobody learns that the messages are lost: {$answer}");
            } catch (DaprException $failure) {
                self::assertSame(503, $failure->getStatusCode());
            }
        }
    }
}
