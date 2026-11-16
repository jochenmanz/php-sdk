<?php

declare(strict_types=1);

use Dapr\Client\Handlers\StateHandler;
use Dapr\Actors\ActorReference;
use Dapr\Client\BindingRequest;
use Dapr\Client\Handlers\BindingHandler;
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
    public function testHandlersHydrateScalarDateResponses(): void
    {
        $date = '2026-11-09T10:00:00.123456+00:00';
        $stack = $this->getHttpClientStack(array_map(
            static fn(): Response => new Response(200, body: json_encode($date)),
            range(1, 4),
        ));
        $actor = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'Actor');
        $results = [
            (new StateHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client)))->get('store', 'key', \DateTimeImmutable::class),
            $actor->invokeActorMethod('POST', $reference, 'method', as: \DateTimeImmutable::class),
            $actor->getActorState($reference, 'key', \DateTimeImmutable::class),
            (new BindingHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client)))
                ->send(new BindingRequest('binding', 'get'), \DateTimeImmutable::class)->data,
        ];
        foreach ($results as $result) {
            self::assertEquals(new \DateTimeImmutable($date), $result);
        }
    }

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
        $handler = new StateHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $result = $handler->getWithEtagAsync('store', 'key', HandlerResponseDto::class)->wait();

        self::assertInstanceOf(HandlerResponseDto::class, $result->value);
        self::assertSame('typed', $result->value->name);
        self::assertSame('version', $result->etag);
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
        $handler = new BindingHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client));

        $result = $handler->send(
            new BindingRequest('binding', 'get'),
            HandlerResponseDto::class,
        );

        self::assertInstanceOf(HandlerResponseDto::class, $result->data);
        self::assertSame('binding', $result->data->name);
    }
}
