<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\InvocationHandler;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GreetingInvocationHandler implements InvocationHandler
{
    #[\Override]
    public function handle(InvocationEvent $event): mixed
    {
        return ['hello' => $event->data['name'] ?? 'nobody', 'via' => $event->httpMethod, 'page' => $event->query['page'] ?? null];
    }
}

class InvocationCallbackTest extends TestCase
{
    public function testAnInvokedMethodReceivesTheCallAndAnswersJson(): void
    {
        $handler = new DaprAppBuilder()->invocation('greet', new GreetingInvocationHandler())->build();

        $response = $handler->handle(
            new ServerRequest('POST', '/greet?page=2', ['Content-Type' => 'application/json'], '{"name":"Ada"}')
                ->withQueryParams(['page' => '2']),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['hello' => 'Ada', 'via' => 'POST', 'page' => '2'], json_decode((string) $response->getBody(), true));
    }

    public function testAClosureMayReturnNothingOrItsOwnResponse(): void
    {
        $handler = new DaprAppBuilder()
            ->invocation('ping', static fn(InvocationEvent $event): null => null, ['GET'])
            ->invocation('orders/{id}', static fn(InvocationEvent $event): Response => new Response(
                201,
                ['X-Order' => $event->parameters['id'] ?? ''],
                $event->body,
            ))
            ->build();

        self::assertSame(200, $handler->handle(new ServerRequest('GET', '/ping'))->getStatusCode());
        self::assertSame(405, $handler->handle(new ServerRequest('POST', '/ping'))->getStatusCode());
        $created = $handler->handle(new ServerRequest('PUT', '/orders/7', [], 'raw'));
        self::assertSame(201, $created->getStatusCode());
        self::assertSame('raw', (string) $created->getBody());
        self::assertSame('7', $created->getHeaderLine('X-Order'), 'Route placeholder should reach the handler');
    }

    public function testAThrowingMethodAnswers500(): void
    {
        $handler = new DaprAppBuilder()
            ->invocation('boom', static fn(InvocationEvent $event): never => throw new RuntimeException('no'))
            ->build();

        self::assertSame(500, $handler->handle(new ServerRequest('POST', '/boom'))->getStatusCode());
    }

    public function testHttpMethodsAreRegisteredInAnyCase(): void
    {
        $handler = new DaprAppBuilder()
            ->invocation('ping', static fn(InvocationEvent $event): string => $event->httpMethod, ['get', 'Post'])
            ->build();

        self::assertSame('"GET"', (string) $handler->handle(new ServerRequest('GET', '/ping'))->getBody());
        self::assertSame('"POST"', (string) $handler->handle(new ServerRequest('POST', '/ping'))->getBody());
        self::assertSame(
            'GET, POST',
            $handler->handle(new ServerRequest('PUT', '/ping'))->getHeaderLine('Allow'),
        );
    }
}
