<?php

declare(strict_types=1);

namespace Dapr\Tests\AppCallback;

use Dapr\AppCallback\Internal\CallbackRoute;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use Dapr\Tests\Fixtures\AppCallback\RecordingTopicHandler;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class TopicSubscriptionTest extends TopicCallbackTestCase
{
    public function testDiscoveryListsHandledAndDeclarationOnlySubscriptionsInTheDaprShape(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('orderpubsub', 'orders'), new RecordingTopicHandler());
            $b->topic(
                new Subscription(
                    'orderpubsub',
                    'refunds',
                    '/refunds',
                    metadata: ['rawPayload' => 'true'],
                    deadLetterTopic: 'refunds-dead',
                    bulkSubscribe: new BulkSubscribe(maxMessagesCount: 50, maxAwaitDurationMs: 1000),
                ),
                static fn(TopicEvent $event): ?DeliveryStatus => null,
            );
            $b->topic(new Subscription('other', 'audit', '/audit'));
        });

        $response = $handler->handle($this->request('GET', '/dapr/subscribe'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            [
                ['pubsubname' => 'orderpubsub', 'topic' => 'orders', 'route' => '/dapr/pubsub/orderpubsub/orders'],
                [
                    'pubsubname' => 'orderpubsub',
                    'topic' => 'refunds',
                    'route' => '/refunds',
                    'metadata' => ['rawPayload' => 'true'],
                    'deadLetterTopic' => 'refunds-dead',
                    'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 50, 'maxAwaitDurationMs' => 1000],
                ],
                ['pubsubname' => 'other', 'topic' => 'audit', 'route' => '/audit'],
            ],
            $this->json($response),
        );
    }

    public function testRoutingRulesAreDiscoveredAndEveryPathReachesTheHandler(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(static function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(
                new Subscription('ps', 'orders', '/orders', rules: [
                    new \Dapr\PubSub\RoutingRule('event.type == "order.created"', '/orders/created'),
                    new \Dapr\PubSub\RoutingRule('event.type == "order.paid"', '/orders/paid'),
                ]),
                $topic,
            );
        });

        self::assertSame(
            [[
                'pubsubname' => 'ps',
                'topic' => 'orders',
                'routes' => [
                    'rules' => [
                        ['match' => 'event.type == "order.created"', 'path' => '/orders/created'],
                        ['match' => 'event.type == "order.paid"', 'path' => '/orders/paid'],
                    ],
                    'default' => '/orders',
                ],
            ]],
            $this->json($handler->handle($this->request('GET', '/dapr/subscribe'))),
        );
        foreach (['/orders', '/orders/created', '/orders/paid'] as $path) {
            self::assertSame(200, $handler->handle($this->request('POST', $path, self::cloudEvent()))->getStatusCode());
        }
        self::assertCount(3, $topic->events);
    }

    public function testDiscoveryOmitsOptionalKeysThatAreUnset(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('ps', 'bulk', '/bulk', bulkSubscribe: new BulkSubscribe()));
        });

        $discovered = $this->json($handler->handle($this->request('GET', '/dapr/subscribe')));

        self::assertSame(['pubsubname', 'topic', 'route', 'bulkSubscribe'], array_keys($discovered[0]));
        self::assertSame(['enabled' => true], $discovered[0]['bulkSubscribe']);
    }

    public function testDiscoveryWithoutSubscriptionsIsAnEmptyList(): void
    {
        $response = $this->handler()->handle($this->request('GET', '/dapr/subscribe'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('[]', (string) $response->getBody());
    }

    public function testDiscoveryIsFixedWhenTheHandlerIsBuilt(): void
    {
        $builder = new DaprAppBuilder()->topic(new Subscription('ps', 'first', '/first'));
        $handler = $builder->build();

        $builder->topic(new Subscription('ps', 'late', '/late'), new RecordingTopicHandler());

        self::assertCount(1, $this->json($handler->handle($this->request('GET', '/dapr/subscribe'))));
        self::assertSame(404, $handler->handle($this->request('POST', '/late', '{}'))->getStatusCode());
    }

    public function testDeclarationOnlyDeliveryFallsThroughToTheFallback(): void
    {
        $handler = $this->handler(function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('ps', 'declared', '/declared'));
            $b->fallback($this->fallback(202, 'the app serves it'));
        });

        self::assertSame(
            [['pubsubname' => 'ps', 'topic' => 'declared', 'route' => '/declared']],
            $this->json($handler->handle($this->request('GET', '/dapr/subscribe'))),
        );
        $response = $handler->handle($this->request('POST', '/declared', self::cloudEvent()));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('the app serves it', (string) $response->getBody());
    }

    public function testATopicRouteAndAnAppRouteMayShareAPathWithDifferentMethods(): void
    {
        $topic = new RecordingTopicHandler();
        $handler = $this->handler(function (DaprAppBuilder $b) use ($topic): void {
            $b->topic(new Subscription('ps', 'orders', '/orders'), $topic);
            $b->fallback($this->fallback(200, 'list of orders'));
        });

        $list = $handler->handle($this->request('GET', '/orders'));
        $delivery = $handler->handle($this->request('POST', '/orders', self::cloudEvent()));

        self::assertSame('list of orders', (string) $list->getBody());
        self::assertSame('{"status":"SUCCESS"}', (string) $delivery->getBody());
        self::assertCount(1, $topic->events);
    }

    public function testRoutesIncludeDiscoveryAndHandledTopicRoutesOnly(): void
    {
        $handler = $this->handler(static function (DaprAppBuilder $b): void {
            $b->topic(new Subscription('ps', 'handled', '/handled'), new RecordingTopicHandler());
            $b->topic(new Subscription('ps', 'declared', '/declared'));
        });

        $described = array_map(
            static fn(CallbackRoute $r): string => implode('|', $r->methods) . ' ' . $r->path,
            $handler->routes(),
        );

        self::assertContains('GET /dapr/subscribe', $described);
        self::assertContains('POST /handled', $described);
        self::assertNotContains('POST /declared', $described);
    }

    public function testTwoHandlersOnTheSameRouteThrowWhenTheHandlerIsBuilt(): void
    {
        $builder = new DaprAppBuilder()
            ->topic(new Subscription('ps', 'a', '/shared'), new RecordingTopicHandler())
            ->topic(new Subscription('ps', 'b', '/shared'), new RecordingTopicHandler());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/shared');

        $builder->build();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedPaths(): iterable
    {
        yield 'config' => ['/dapr/config'];
        yield 'discovery' => ['/dapr/subscribe'];
        yield 'health' => ['/healthz'];
        yield 'actors' => ['/actors/T/1'];
        yield 'jobs' => ['/job/nightly'];
    }

    #[DataProvider('reservedPaths')]
    public function testATopicRouteOnAReservedPathThrowsWhenTheHandlerIsBuilt(string $path): void
    {
        $builder = new DaprAppBuilder()->topic(new Subscription('ps', 'a', $path), new RecordingTopicHandler());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');

        $builder->build();
    }

    public function testADeclarationOnlySubscriptionMayUseAnyRoute(): void
    {
        $handler = new DaprAppBuilder()->topic(new Subscription('ps', 'a', '/healthz'))->build();

        self::assertSame(200, $handler->handle($this->request('GET', '/healthz'))->getStatusCode());
    }

    private function fallback(int $status, string $body): RequestHandlerInterface
    {
        return new readonly class($status, $body) implements RequestHandlerInterface {
            public function __construct(
                private int $status,
                private string $body,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response($this->status, [], $this->body);
            }
        };
    }
}
