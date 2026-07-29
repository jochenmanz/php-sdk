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
        $result = $handler->getConfiguration('my-config', ['key1', 'key2']);

        $this->assertSame('val1', $result['key1']['value']);
        $this->assertSame('1', $result['key1']['version']);
        $this->assertSame('val2', $result['key2']['value']);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/configuration/my-config', $request);
        $this->assertStringContainsString('key1', $request->getUri()->getQuery());
        $this->assertStringContainsString('key2', $request->getUri()->getQuery());
    }

    public function testGetConfigurationWithMetadata(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['key1' => ['value' => 'val1', 'version' => '1']])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $handler->getConfiguration('my-config', metadata: ['zone' => 'west']);

        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('metadata.zone=west', $request);
    }

    public function testGetConfigurationNoKeys(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([])),
        ]);
        $handler = $this->getNewConfigurationHandler($stack->client);
        $result = $handler->getConfiguration('my-config');

        $this->assertSame([], $result);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/configuration/my-config', $request);
    }
}
