<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\PubSub\CloudEvent;
use Dapr\PubSub\Topic;
use Dapr\Tests\DaprTests;
use DateTimeImmutable;

class PubSubHandlerTest extends DaprTests
{
    public function testSimplePublish()
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(204),
        ]);
        $handler = $this->getNewPubSubHandler($container->client);
        $topic = new Topic('pubsub', 'topic', $handler, $this->resolve(\Psr\Log\LoggerInterface::class));
        $topic->publish(['my' => 'event'], ['test' => 'meta']);

        $request = $container->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/publish/pubsub/topic', $request);
        $this->assertRequestQueryString('metadata.test=meta', $request);
        $this->assertRequestHasHeaders(['Content-Type' => 'application/json'], $request);
        $this->assertRequestBody(json_encode(['my' => 'event']), $request);
    }

    public function testBinaryPublish()
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(204),
        ]);
        $handler = $this->getNewPubSubHandler($container->client);
        $topic = new Topic('pubsub', 'test', $handler, $this->resolve(\Psr\Log\LoggerInterface::class));
        $topic->publish('data', contentType: 'application/octet-stream');

        $request = $container->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/publish/pubsub/test', $request);
        $this->assertRequestQueryString('', $request);
        $this->assertRequestHasHeaders(['Content-Type' => 'application/octet-stream'], $request);
        $this->assertRequestBody('data', $request);
    }

    public function testPlainTextIsSentAsIsAndAJsonStringStillEncoded(): void
    {
        $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(204), new \GuzzleHttp\Psr7\Response(204)]);
        $handler = $this->getNewPubSubHandler($container->client);

        $handler->publish('pubsub', 'test', 'hello', contentType: 'text/plain');
        $handler->publish('pubsub', 'test', 'hello');

        $this->assertSame('hello', (string) $container->history[0]['request']->getBody());
        $this->assertSame('"hello"', (string) $container->history[1]['request']->getBody());
    }

    public function testPublishBulkSendsASparseListOfMessagesAsAList(): void
    {
        $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(204)]);
        $handler = $this->getNewPubSubHandler($container->client);

        $handler->publishBulk('pubsub', 'test', [1 => ['name' => 'one'], 5 => ['name' => 'five']]);

        $body = (string) $container->history[0]['request']->getBody();
        $this->assertTrue(array_is_list(json_decode($body, true, flags: JSON_THROW_ON_ERROR)));
        $this->assertStringStartsWith('[', $body);
    }

    public function testCloudEventPublish()
    {
        $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(204)]);
        $handler = $this->getNewPubSubHandler($container->client);

        $event = new CloudEvent(
            id: 'id',
            source: 'source',
            type: 'type',
            data: ['my' => 'event'],
            dataContentType: 'application/json',
            subject: 'subject',
            time: new DateTimeImmutable('2020-12-12T20:47:00+00:00Z'),
        );

        $topic = new Topic('pubsub', 'test', $handler, $this->resolve(\Psr\Log\LoggerInterface::class));
        $topic->publish($event);

        $request = $container->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/publish/pubsub/test', $request);
        $this->assertRequestQueryString('', $request);
        $this->assertRequestHasHeaders(['Content-Type' => 'application/cloudevents+json'], $request);
        $this->assertRequestBody(
            '{"id":"id","source":"source","specversion":"1.0","type":"type","datacontenttype":"application\/json","subject":"subject","time":"2020-12-12T20:47:00Z","data":{"my":"event"}}',
            $request,
        );
    }

    public function testCloudEventsArePublishedWithTheirOwnContentType(): void
    {
        $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(204), new \GuzzleHttp\Psr7\Response(204)]);
        $handler = $this->getNewPubSubHandler($container->client);
        $attributes = ['id' => 'e', 'source' => 's', 'specversion' => '1.0', 'type' => 't', 'data' => 1];
        $event = CloudEvent::fromArray($attributes);

        $handler->publish('pubsub', 'topic', $event, contentType: 'text/plain');
        $handler->publishBulk('pubsub', 'topic', [
            $event,
            ['event' => $event],
            ['event' => $event, 'contentType' => 'application/json'],
            ['id' => 1],
        ]);

        [$single, $bulk] = array_column($container->history, 'request');
        self::assertSame('application/cloudevents+json', $single->getHeaderLine('Content-Type'));
        self::assertSame($attributes, json_decode((string) $single->getBody(), true));
        $entries = json_decode((string) $bulk->getBody(), true);
        self::assertSame(
            ['application/cloudevents+json', 'application/cloudevents+json', 'application/json', 'application/json'],
            array_column($entries, 'contentType'),
        );
        self::assertSame(
            [$attributes, $attributes, $attributes, ['id' => 1]],
            array_column($entries, 'event'),
        );
    }

    public function testParsingCloudEvent()
    {
        $eventjson = <<<JSON
            {
                "specversion" : "1.0",
                "type" : "xml.message",
                "source" : "https://example.com/message",
                "subject" : "Test XML Message",
                "id" : "id-1234-5678-9101",
                "time" : "2020-09-23T06:23:21Z",
                "datacontenttype" : "text/xml",
                "data" : "<note><to>User1</to><from>user2</from><message>hi</message></note>"
            }
            JSON;
        $event = CloudEvent::parse($eventjson);
        $this->assertSame('https://example.com/message', $event->source);
    }

    public function testPublishBulkReturnsResponseOnSuccess(): void
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(204),
        ]);
        $handler = $this->getNewPubSubHandler($container->client);

        $response = $handler->publishBulk('pubsub', 'topic', [
            [
                'entryId' => 'a',
                'event' => ['id' => 1],
                'contentType' => 'application/cloudevents+json',
                'metadata' => ['source' => 'test'],
            ],
            ['entryId' => 'b', 'event' => ['id' => 2]],
        ]);

        $this->assertInstanceOf(\Dapr\Client\BulkPublishResponse::class, $response);
        $this->assertFalse($response->hasFailedMessages());
        $this->assertSame([], $response->failedMessages);

        $request = $container->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/publish/bulk/pubsub/topic', $request);
        $this->assertRequestBody(
            json_encode([
                [
                    'entryId' => 'a',
                    'event' => ['id' => 1],
                    'contentType' => 'application/cloudevents+json',
                    'metadata' => ['source' => 'test'],
                ],
                [
                    'entryId' => 'b',
                    'event' => ['id' => 2],
                    'contentType' => 'application/json',
                    'metadata' => (object) [],
                ],
            ]),
            $request,
        );
    }

    public function testPublishBulkGeneratesUniqueEntryIds(): void
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(204),
        ]);
        $handler = $this->getNewPubSubHandler($container->client);

        $payload = ['event' => 'order.created', 'id' => 1, 'metadata' => ['warehouse' => 'west']];
        $handler->publishBulk('pubsub', 'topic', [$payload, ['id' => 2]]);

        $entries = json_decode((string) $container->history[0]['request']->getBody(), true);
        $this->assertSame($payload, $entries[0]['event']);
        $this->assertSame([], $entries[0]['metadata']);
        $this->assertSame(['id' => 2], $entries[1]['event']);
        $this->assertNotSame('', $entries[0]['entryId']);
        $this->assertNotSame($entries[0]['entryId'], $entries[1]['entryId']);
    }

    public function testPublishBulkWithMetadata(): void
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(204),
        ]);
        $handler = $this->getNewPubSubHandler($container->client);

        $handler->publishBulk(
            'pubsub',
            'topic',
            [
                ['event' => ['id' => 1]],
                ['event' => null],
            ],
            metadata: ['source' => 'test'],
        );

        $request = $container->history[0]['request'];
        $this->assertRequestQueryString('metadata.source=test', $request);
        $entries = json_decode((string) $request->getBody(), true);
        $this->assertSame(['id' => 1], $entries[0]['event']);
        $this->assertNull($entries[1]['event']);
    }

    /** @return iterable<string, array{bool}> */
    public static function httpErrorSettings(): iterable
    {
        yield 'Guzzle rejects errors' => [true];
        yield 'transport rejects errors' => [false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('httpErrorSettings')]
    public function testPublishBulkReturnsFailedMessages(bool $httpErrors): void
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(500, body: json_encode([
                'failedEntries' => [
                    ['entryId' => 'msg-1', 'error' => 'Delivery failed'],
                ],
                'errorCode' => 'ERR_PUBSUB_PUBLISH_MESSAGE',
            ])),
        ]);
        $handler = $this->getNewPubSubHandler(new \GuzzleHttp\Client([
            'handler' => $container->client->getConfig('handler'),
            'http_errors' => $httpErrors,
        ]));

        $response = $handler->publishBulk('pubsub', 'topic', [
            ['entryId' => 'msg-1', 'event' => ['id' => 1]],
            ['entryId' => 'msg-2', 'event' => ['id' => 2]],
        ]);

        $this->assertTrue($response->hasFailedMessages());
        $this->assertCount(1, $response->failedMessages);
        $this->assertInstanceOf(\Dapr\Client\BulkPublishFailedEntry::class, $response->failedMessages[0]);
        $this->assertSame('msg-1', $response->failedMessages[0]->entryId);
        $this->assertSame('Delivery failed', $response->failedMessages[0]->error);
        $this->assertSame('msg-1', $response->failedMessages[0]->originalMessage['entryId']);
        $this->assertSame(['id' => 1], $response->failedMessages[0]->originalMessage['event']);
    }

    public function testPublishBulkPartialFailureOnSuccessStatusKeepsOriginalMessages(): void
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(200, body: json_encode([
                'failedEntries' => [
                    ['entryId' => 'msg-2', 'error' => 'Delivery failed'],
                    ['entryId' => 'never-sent'],
                ],
            ])),
        ]);
        $handler = $this->getNewPubSubHandler($container->client);

        $response = $handler->publishBulk('pubsub', 'topic', [
            ['entryId' => 'msg-1', 'event' => ['id' => 1]],
            ['entryId' => 'msg-2', 'event' => ['id' => 2]],
        ]);

        $this->assertCount(2, $response->failedMessages);
        $this->assertSame(['id' => 2], $response->failedMessages[0]->originalMessage['event']);
        $this->assertSame('never-sent', $response->failedMessages[1]->entryId);
        $this->assertSame('Unknown error', $response->failedMessages[1]->error);
        $this->assertSame([], $response->failedMessages[1]->originalMessage);
    }

    public function testPublishBulkHttpErrorNamingUnknownEntryHasNoOriginalMessage(): void
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(500, body: json_encode([
                'failedEntries' => [['entryId' => 'never-sent', 'error' => 'boom']],
            ])),
        ]);
        $handler = $this->getNewPubSubHandler($container->client);

        $response = $handler->publishBulk('pubsub', 'topic', [['entryId' => 'msg-1', 'event' => ['id' => 1]]]);

        $this->assertCount(1, $response->failedMessages);
        $this->assertSame('never-sent', $response->failedMessages[0]->entryId);
        $this->assertSame([], $response->failedMessages[0]->originalMessage);
    }

    public function testPublishBulkNonJsonErrorThrowsLikeASinglePublish(): void
    {
        $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(503, body: 'upstream unavailable')]);
        $handler = $this->getNewPubSubHandler($container->client);

        try {
            $handler->publishBulk('pubsub', 'topic', [['entryId' => 'msg-1', 'event' => ['id' => 1]]]);
            $this->fail('A failure without per-entry details must be thrown');
        } catch (\Dapr\Exceptions\DaprException $failure) {
            $this->assertSame(503, $failure->getStatusCode());
            $this->assertSame('upstream unavailable', $failure->getMessage());
        }
    }

    public function testMalformedFailureReportsThrowTheFailure(): void
    {
        $malformed = [
            '{"failedEntries":"x"}',
            '{"failedEntries":["x"]}',
            '{"failedEntries":[{"entryId":[]}]}',
            '{"failedEntries":[]}',
            '{"failedEntries":[{"error":"boom"}]}',
            '{"failedEntries":[{"entryId":"","error":"boom"}]}',
            '{"failedEntries":[{"entryId":"msg-1","error":"boom"},{"error":"no id"}]}',
        ];
        foreach ($malformed as $body) {
            $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(503, body: $body)]);

            try {
                $this->getNewPubSubHandler($container->client)->publishBulk('pubsub', 'topic', [
                    ['entryId' => 'msg-1', 'event' => ['id' => 1]],
                ]);
                $this->fail("A malformed report must be thrown: {$body}");
            } catch (\Dapr\Exceptions\DaprException $failure) {
                $this->assertSame(503, $failure->getStatusCode());
            }
        }
    }

    public function testPublishBulkErrorWithoutAReportThrows(): void
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(500, body: json_encode(['error' => 'Internal error'])),
        ]);
        $handler = $this->getNewPubSubHandler($container->client);

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->publishBulk('pubsub', 'topic', [['entryId' => 'msg-1', 'event' => ['id' => 1]]]);
    }

    public function testParsingBinaryEvent()
    {
        $eventjson = <<<JSON
            {
                "specversion" : "1.0",
                "type" : "xml.message",
                "source" : "https://example.com/message",
                "subject" : "Test binary Message",
                "id" : "id-1234-5678-9101",
                "time" : "2020-09-23T06:23:21Z",
                "datacontenttype" : "application/octet-stream",
                "data" : "ZGF0YQ==",
                "data_base64": "ZGF0YQ=="
            }
            JSON;
        $event = CloudEvent::parse($eventjson);
        $this->assertSame('data', $event->data);
    }

    public function testAFailedPublishThrows(): void
    {
        $container = $this->getHttpClientStack([
            new \GuzzleHttp\Psr7\Response(404, body: '{"errorCode":"ERR_PUBSUB_NOT_FOUND","message":"pubsub nope not found"}'),
        ]);
        $topic = new Topic('nope', 'topic', $this->getNewPubSubHandler($container->client), new \Psr\Log\NullLogger());

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $this->expectExceptionMessage('ERR_PUBSUB_NOT_FOUND: pubsub nope not found');
        $topic->publish(['my' => 'event']);
    }

    public function testPublishBulkSendsAnEnvelopesEmptyMetadataAsAnObject(): void
    {
        $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(204)]);

        $this->getNewPubSubHandler($container->client)->publishBulk('pubsub', 'test', [
            ['event' => ['x' => 1], 'entryId' => '1', 'metadata' => []],
        ]);

        $this->assertStringContainsString('"metadata":{}', (string) $container->history[0]['request']->getBody());
    }

    /** @return iterable<string, array{string}> */
    public static function malformedBulkAnswers(): iterable
    {
        yield 'string' => ['"ok"'];
        yield 'non-list failedEntries' => ['{"failedEntries":"bad"}'];
        yield 'non-object failed entry' => ['{"failedEntries":["x"]}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedBulkAnswers')]
    public function testAMalformedBulkAnswerIsAMalformedResponse(string $body): void
    {
        $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(200, body: $body)]);

        $this->expectException(\Dapr\Exceptions\MalformedResponse::class);
        $this->getNewPubSubHandler($container->client)->publishBulk('pubsub', 'test', [['x' => 1]]);
    }

    public function testPublishingThroughATopicDoesNotLogTheEvent(): void
    {
        $container = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(204)]);
        $logger = new class extends \Psr\Log\AbstractLogger {
            public string $log = '';

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->log .= $message . json_encode($context);
            }
        };

        new Topic('pubsub', 'orders', $this->getNewPubSubHandler($container->client), $logger)->publish(['card' => '4111']);

        self::assertStringContainsString('orders', $logger->log);
        self::assertStringNotContainsString('4111', $logger->log);
    }

    public function testAStringIsEncodedForEverySpellingOfAJsonContentType(): void
    {
        $stack = $this->getHttpClientStack([new \GuzzleHttp\Psr7\Response(204)]);

        $this->getNewPubSubHandler($stack->client)->publish('pubsub', 'topic', 'text', contentType: 'Application/JSON');

        $this->assertRequestBody('"text"', $stack->history[0]['request']);
    }
}
