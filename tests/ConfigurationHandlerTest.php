<?php

use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

class ConfigurationHandlerTest extends DaprTests
{
    public function testGetConfiguration(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'key1' => ['value' => 'val1', 'version' => '1'],
                'key2' => ['value' => 'val2', 'version' => '2'],
            ])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $result = $handler->get('my-config', ['key1', 'key2']);

        $this->assertSame('val1', $result['key1']->value);
        $this->assertSame('1', $result['key1']->version);
        $this->assertSame('val2', $result['key2']->value);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/configuration/my-config', $request);
        $this->assertSame('key=key1&key=key2', $request->getUri()->getQuery());
    }

    public function testGetConfigurationWithMetadata(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['key1' => ['value' => 'val1', 'version' => '1']])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $handler->get('my-config', metadata: ['zone' => 'west']);

        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('metadata.zone=west', $request);
    }

    public function testGetConfigurationNoKeys(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $result = $handler->get('my-config');

        $this->assertSame([], $result);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/configuration/my-config', $request);
    }

    public function testSubscribeProcessesSseEvents(): void
    {
        $sseBody = "data: {\"id\":\"1\",\"items\":{\"key1\":{\"value\":\"val1\",\"version\":\"1\"}}}\n\ndata: {\"id\":\"2\",\"items\":{\"key2\":{\"value\":\"val2\",\"version\":\"2\",\"metadata\":{\"zone\":\"west\"}}}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $events = [];
        $handler->subscribe('my-config', function ($event, $stream) use (&$events): void {
            $events[] = $event;
        }, keys: ['key1', 'key2']);

        $this->assertCount(2, $events);
        $this->assertSame('1', $events[0]->id);
        $this->assertArrayHasKey('key1', $events[0]->items);
        $this->assertSame('val1', $events[0]->items['key1']->value);
        $this->assertSame('1', $events[0]->items['key1']->version);
        $this->assertSame('2', $events[1]->id);
        $this->assertArrayHasKey('key2', $events[1]->items);
        $this->assertSame('val2', $events[1]->items['key2']->value);
        $this->assertSame('2', $events[1]->items['key2']->version);
        $this->assertSame(['zone' => 'west'], $events[1]->items['key2']->metadata);
    }

    public function testSubscribeWithKeys(): void
    {
        $sseBody = "data: {\"id\":\"1\",\"items\":{\"key1\":{\"value\":\"val1\",\"version\":\"1\"}}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $events = [];
        $handler->subscribe('my-config', function ($event, $stream) use (&$events): void {
            $events[] = $event;
        }, keys: ['key1']);

        $this->assertCount(1, $events);
        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/configuration/my-config/subscribe', $request);
        $this->assertStringContainsString('key1', $request->getUri()->getQuery());
    }

    public function testSubscribeWithMetadata(): void
    {
        $sseBody = "data: {\"id\":\"1\",\"items\":{}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $events = [];
        $handler->subscribe('my-config', function ($event, $stream) use (&$events): void {
            $events[] = $event;
        }, keys: ['key1'], metadata: ['zone' => 'east']);

        $this->assertCount(1, $events);
        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('key=key1&metadata.zone=east', $request);
    }

    public function testSubscribeStopWorks(): void
    {
        $sseBody = "data: {\"id\":\"1\",\"items\":{\"key1\":{\"value\":\"val1\",\"version\":\"1\"}}}\n\ndata: {\"id\":\"2\",\"items\":{\"key2\":{\"value\":\"val2\",\"version\":\"2\"}}}\n\ndata: {\"id\":\"3\",\"items\":{\"key3\":{\"value\":\"val3\",\"version\":\"3\"}}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
            new Response(200),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $events = [];
        $handler->subscribe('my-config', function ($event, $stream) use (&$events): void {
            $events[] = $event;
            if (\count($events) >= 2) {
                $stream->stop();
            }
        });

        $this->assertCount(2, $events);
        $this->assertSame('2', $events[1]->id);
    }

    public function testStoppingUnsubscribesOnTheSidecar(): void
    {
        $sseBody = "data: {\"id\":\"sub-1\",\"items\":{}}\n\ndata: {\"id\":\"sub-1\",\"items\":{}}\n\n";
        $stack = $this->getHttpClientStack([
            new Response(200, body: $sseBody, headers: ['Content-Type' => 'text/event-stream']),
            new Response(200),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        $stream = $handler->subscribe('my-config', static function ($event, $stream): void {
            $stream->stop();
        });

        $this->assertSame('sub-1', $stream->getSubscriptionId());
        $this->assertCount(2, $stack->history);
        $this->assertRequestUri('/v1.0/configuration/my-config/sub-1/unsubscribe', $stack->history[1]['request']);
    }

    public function testAFailedUnsubscribeStillClosesTheStream(): void
    {
        $body = \GuzzleHttp\Psr7\Utils::streamFor("data: {\"id\":\"sub-1\",\"items\":{}}\n\n");
        $stack = $this->getHttpClientStack([
            new Response(200, body: $body, headers: ['Content-Type' => 'text/event-stream']),
            new Response(500),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);

        try {
            $handler->subscribe('my-config', static function ($event, $stream): void {
                $stream->stop();
            });
            self::fail('expected the unsubscribe failure');
        } catch (\Dapr\Exceptions\DaprException) {
            self::assertFalse($body->isReadable(), 'the stream is closed');
        }
    }
}
