<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\RoutingRule;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class TopicSubscriptionTest extends CallbackTestCase
{
    public function testDiscoveryTellsDaprEverySubscriptionWithItsOptions(): void
    {
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->topic(new Subscription('ps', 'orders'), new RecordingTopicHandler())
            ->topic(new Subscription(
                'ps',
                'refunds',
                '/refunds',
                metadata: ['rawPayload' => true, 'ttl' => 5],
                deadLetterTopic: 'refunds-dead',
                bulkSubscribe: new BulkSubscribe(maxMessagesCount: 50, maxAwaitDurationMs: 1000),
            ), new RecordingTopicHandler())
            ->topic(new Subscription('ps', 'bulk', '/bulk', bulkSubscribe: new BulkSubscribe()), new RecordingTopicHandler()));

        $response = $handler->handle($this->request('GET', '/dapr/subscribe'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame([
            ['pubsubname' => 'ps', 'topic' => 'orders', 'route' => '/dapr/pubsub/ps/orders'],
            [
                'pubsubname' => 'ps',
                'topic' => 'refunds',
                'route' => '/refunds',
                'metadata' => ['rawPayload' => 'true', 'ttl' => '5'],
                'deadLetterTopic' => 'refunds-dead',
                'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 50, 'maxAwaitDurationMs' => 1000],
            ],
            ['pubsubname' => 'ps', 'topic' => 'bulk', 'route' => '/bulk', 'bulkSubscribe' => ['enabled' => true]],
        ], $this->json($response));
    }

    public function testDiscoveryWithoutSubscriptionsIsAnEmptyList(): void
    {
        self::assertSame('[]', (string) $this->handler()->handle($this->request('GET', '/dapr/subscribe'))->getBody());
    }

    public function testEveryPathOfARoutingRuleReachesTheHandler(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b->topic(new Subscription('ps', 'orders', '/orders', rules: [
            new RoutingRule('event.type == "order.created"', '/orders/created'),
            new RoutingRule('event.type == "order.paid"', '/orders/paid'),
            new RoutingRule('event.type == "order.sent"', '/orders'),
        ]), $topic));

        self::assertSame(
            [
                'rules' => [
                    ['match' => 'event.type == "order.created"', 'path' => '/orders/created'],
                    ['match' => 'event.type == "order.paid"', 'path' => '/orders/paid'],
                    ['match' => 'event.type == "order.sent"', 'path' => '/orders'],
                ],
                'default' => '/orders',
            ],
            $this->json($handler->handle($this->request('GET', '/dapr/subscribe')))[0]['routes'],
        );
        foreach (['/orders', '/orders/created', '/orders/paid'] as $path) {
            $handler->handle($this->request('POST', $path, self::cloudEvent()));
        }
        self::assertCount(3, $topic->events);
    }

    public function testTheAppItselfServesASubscriptionWithoutAHandler(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static fn(DaprAppBuilder $b) => $b
            ->topic(new Subscription('ps', 'declared', '/declared'))
            ->topic(new Subscription('ps', 'root', '/'), $topic)
            ->fallback(new class implements RequestHandlerInterface {
                #[\Override]
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(202, [], 'the app serves it');
                }
            }));

        self::assertSame(
            [
                ['pubsubname' => 'ps', 'topic' => 'declared', 'route' => '/declared'],
                ['pubsubname' => 'ps', 'topic' => 'root', 'route' => '/'],
            ],
            $this->json($handler->handle($this->request('GET', '/dapr/subscribe'))),
        );
        self::assertSame(
            'the app serves it',
            (string) $handler->handle($this->request('POST', '/declared', self::cloudEvent()))->getBody(),
        );
        $handler->handle($this->request('POST', '/', self::cloudEvent()));
        self::assertCount(1, $topic->events, 'The others still have their handlers');
    }
}
