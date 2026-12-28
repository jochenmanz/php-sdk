<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\InvocationEvent;
use GuzzleHttp\Psr7\Response;

final class InvocationCallbackTest extends CallbackTestCase
{
    public function testAnInvokedMethodReceivesTheCallAndAnswersJson(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->invocation(
            '/greet',
            static fn(InvocationEvent $event): array => [$event->httpMethod, $event->data['name'], $event->query['page'], $event->contentType],
        ));

        $response = $handler->handle(
            $this->request('POST', '/greet?page=2', '{"name":"Ada"}', ['Content-Type' => 'application/json'])
                ->withQueryParams(['page' => '2']),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['POST', 'Ada', '2', 'application/json'], $this->json($response));
    }

    public function testAMethodMayAnswerNothingOrItsOwnResponse(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->invocation('ping', static fn(): null => null)
            ->invocation('orders', static fn(InvocationEvent $event): Response => new Response(201, ['X-Order' => '7'], $event->body)));

        $empty = $handler->handle($this->request('GET', '/ping'));
        self::assertSame([200, ''], [$empty->getStatusCode(), (string) $empty->getBody()]);
        $created = $handler->handle($this->request('PUT', '/orders', 'raw'));
        self::assertSame(201, $created->getStatusCode());
        self::assertSame('raw', (string) $created->getBody());
        self::assertSame('7', $created->getHeaderLine('X-Order'));
    }
}
