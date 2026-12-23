<?php

declare(strict_types=1);

namespace Dapr\Tests\PubSub;

use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SubscriptionTest extends TestCase
{
    public function testPositionalConstructorStillTakesPubsubTopicAndRoute(): void
    {
        $subscription = new Subscription('orderpubsub', 'orders', '/orders');

        self::assertSame('orderpubsub', $subscription->pubsubName);
        self::assertSame('orders', $subscription->topic);
        self::assertSame('/orders', $subscription->route);
        self::assertSame([], $subscription->metadata);
        self::assertNull($subscription->deadLetterTopic);
        self::assertNull($subscription->bulkSubscribe);
    }

    public function testRouteDefaultsToTheDaprPubsubPathWithEncodedSegments(): void
    {
        self::assertSame('/dapr/pubsub/orderpubsub/orders', new Subscription('orderpubsub', 'orders')->route);
        self::assertSame('/dapr/pubsub/my%20ps/a%2Fb%3Ac', new Subscription('my ps', 'a/b:c')->route);
        self::assertSame(
            '/dapr/pubsub/ps/orders.v1_new-2~',
            new Subscription('ps', 'orders.v1_new-2~')->route,
            'Unreserved characters remain unencoded',
        );
    }

    public function testAnExplicitRouteIsKeptVerbatim(): void
    {
        self::assertSame('/a b/{x}', new Subscription('ps', 'orders', '/a b/{x}')->route);
    }

    public function testJsonHasOnlyTheRequiredKeysWhenNothingOptionalIsSet(): void
    {
        $json = json_decode(json_encode(new Subscription('orderpubsub', 'orders', '/orders'), JSON_THROW_ON_ERROR), true);

        self::assertSame(['pubsubname' => 'orderpubsub', 'topic' => 'orders', 'route' => '/orders'], $json);
    }

    public function testJsonCarriesMetadataDeadLetterTopicAndBulkSubscribe(): void
    {
        $subscription = new Subscription(
            'orderpubsub',
            'orders',
            '/orders',
            metadata: ['rawPayload' => 'true'],
            deadLetterTopic: 'orders-dead',
            bulkSubscribe: new BulkSubscribe(maxMessagesCount: 50, maxAwaitDurationMs: 1000),
        );

        self::assertSame(
            [
                'pubsubname' => 'orderpubsub',
                'topic' => 'orders',
                'route' => '/orders',
                'metadata' => ['rawPayload' => 'true'],
                'deadLetterTopic' => 'orders-dead',
                'bulkSubscribe' => ['enabled' => true, 'maxMessagesCount' => 50, 'maxAwaitDurationMs' => 1000],
            ],
            json_decode(json_encode($subscription, JSON_THROW_ON_ERROR), true),
        );
    }

    public function testBulkSubscribeOmitsLimitsThatAreUnset(): void
    {
        self::assertSame('{"enabled":true}', json_encode(new BulkSubscribe(), JSON_THROW_ON_ERROR));
        self::assertSame(
            '{"enabled":true,"maxMessagesCount":10}',
            json_encode(new BulkSubscribe(maxMessagesCount: 10), JSON_THROW_ON_ERROR),
        );
    }

    public function testBulkSubscribeRejectsNonPositiveLimits(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BulkSubscribe(maxMessagesCount: 0);
    }
}
