<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\MetadataResponse;
use Dapr\Client\RegisteredActor;
use Dapr\Client\RegisteredComponent;
use Dapr\Tests\DaprTests;
use GuzzleHttp\Psr7\Response;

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
        $metadata = $handler->get();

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

    public function testGetMetadataHandlesOmittedZeroValues(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'id' => 'my-app',
                'actors' => [['type' => 'MyActor']],
                'components' => [['name' => 'echo', 'type' => 'conversation.echo']],
            ])),
        ]);
        $metadata = $this->getNewMetadataHandler($stack->client)->get();

        $this->assertSame(0, $metadata->actors[0]->count);
        $this->assertSame('', $metadata->components[0]->version);
    }

    public function testGetMetadataThrowsOnFailure(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(500),
        ]);
        $handler = $this->getNewMetadataHandler($stack->client);

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->get();
    }

    public function testSetMetadataReturnsTrueOnSuccess(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200),
        ]);
        $handler = $this->getNewMetadataHandler($stack->client);
        $handler->set('deploy-version', '1.2.3');

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('PUT', $request);
        $this->assertRequestUri('/v1.0/metadata/deploy-version', $request);
        $this->assertRequestHasHeaders(['Content-Type' => 'text/plain'], $request);
        $this->assertRequestBody('1.2.3', $request);
    }

    public function testSetMetadataThrowsOnFailure(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(500),
        ]);
        $handler = $this->getNewMetadataHandler($stack->client);

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->set('deploy-version', '1.2.3');
    }

    public function testSetMetadataUrlEncodesKey(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200),
        ]);
        $handler = $this->getNewMetadataHandler($stack->client);
        $handler->set('my/key', 'value');

        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/metadata/my%2Fkey', $request);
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
        $metadata = $handler->get();

        $this->assertInstanceOf(MetadataResponse::class, $metadata);
        $this->assertSame('empty-app', $metadata->id);
        $this->assertSame([], $metadata->actors);
        $this->assertSame([], $metadata->extended);
        $this->assertSame([], $metadata->components);
    }
}
