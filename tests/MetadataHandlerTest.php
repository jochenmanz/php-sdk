<?php

use Dapr\Client\MetadataResponse;
use Dapr\Client\RegisteredActor;
use Dapr\Client\RegisteredComponent;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

class MetadataHandlerTest extends DaprTests
{
    public function testGetMetadataReturnsTypedResponse(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'id' => 'my-app',
                'actors' => [
                    ['type' => 'MyActor', 'count' => 2],
                ],
                'extended' => ['key' => 'value'],
                'components' => [
                    ['name' => 'statestore', 'type' => 'state.redis', 'version' => 'v1'],
                ],
            ])),
        ]);
        $handler = $this->getNewMetadataHandler($stack->client);
        $metadata = $handler->getMetadata();

        $this->assertInstanceOf(MetadataResponse::class, $metadata);
        $this->assertSame('my-app', $metadata->id);
        $this->assertCount(1, $metadata->actors);
        $this->assertInstanceOf(RegisteredActor::class, $metadata->actors[0]);
        $this->assertSame('MyActor', $metadata->actors[0]->type);
        $this->assertSame(2, $metadata->actors[0]->count);
        $this->assertSame(['key' => 'value'], $metadata->extended);
        $this->assertCount(1, $metadata->components);
        $this->assertInstanceOf(RegisteredComponent::class, $metadata->components[0]);
        $this->assertSame('statestore', $metadata->components[0]->name);
        $this->assertSame('state.redis', $metadata->components[0]->type);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/metadata', $request);
    }

    public function testGetMetadataReturnsNullOnFailure(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(500),
        ]);
        $handler = $this->getNewMetadataHandler($stack->client);
        $metadata = $handler->getMetadata();

        $this->assertNull($metadata);
    }

    public function testGetMetadataHandlesEmptyArrays(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'id' => 'empty-app',
                'actors' => [],
                'extended' => [],
                'components' => [],
            ])),
        ]);
        $handler = $this->getNewMetadataHandler($stack->client);
        $metadata = $handler->getMetadata();

        $this->assertInstanceOf(MetadataResponse::class, $metadata);
        $this->assertSame('empty-app', $metadata->id);
        $this->assertSame([], $metadata->actors);
        $this->assertSame([], $metadata->extended);
        $this->assertSame([], $metadata->components);
    }
}
