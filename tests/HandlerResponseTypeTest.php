<?php

declare(strict_types=1);

use Dapr\Client\Handlers\StateHandler;
use Dapr\Actors\ActorReference;
use Dapr\Client\BindingRequest;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\PromiseHandler;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

class HandlerResponseDto
{
    public function __construct(public readonly string $name) {}

    public static function fromArray(array $data): self
    {
        return new self($data['name']);
    }
}

class HandlerResponseTypeTest extends DaprTests
{
    public function testActorInvocationHonorsRequestedResponseType(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{"name":"actor"}')]);
        $handler = $this->getNewActorHandler($stack->client);

        $result = $handler->invokeActorMethod(
            'POST',
            new ActorReference('id', 'Actor'),
            'method',
            as: HandlerResponseDto::class,
        );

        self::assertInstanceOf(HandlerResponseDto::class, $result);
        self::assertSame('actor', $result->name);
    }

    public function testStateResponseHonorsRequestedTypeAndPreservesEtag(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, ['Etag' => 'version'], '{"name":"typed"}')]);
        $handler = new StateHandler($stack->client, new PromiseHandler());

        $result = $handler->getStateAndEtagAsync('store', 'key', HandlerResponseDto::class)->wait();

        self::assertInstanceOf(HandlerResponseDto::class, $result['value']);
        self::assertSame('typed', $result['value']->name);
        self::assertSame('version', $result['etag']);
    }

    public function testActorStateHonorsRequestedResponseType(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{"name":"actor-state"}')]);
        $handler = $this->getNewActorHandler($stack->client);

        $result = $handler->getActorState(
            new ActorReference('id', 'Actor'),
            'key',
            HandlerResponseDto::class,
        );

        self::assertInstanceOf(HandlerResponseDto::class, $result);
        self::assertSame('actor-state', $result->name);
    }

    public function testBindingResponseHonorsRequestedDataType(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '{"name":"binding"}')]);
        $handler = new BindingHandler($stack->client, new PromiseHandler());

        $result = $handler->invokeBinding(
            new BindingRequest('binding', 'get'),
            HandlerResponseDto::class,
        );

        self::assertInstanceOf(HandlerResponseDto::class, $result->data);
        self::assertSame('binding', $result->data->name);
    }
}
