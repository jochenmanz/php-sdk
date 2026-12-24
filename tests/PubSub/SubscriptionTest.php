<?php

declare(strict_types=1);

namespace Dapr\Tests\PubSub;

use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SubscriptionTest extends TestCase
{
    public function testTheDefaultRouteIsAPathEvenIfTheNamesHoldSpecialCharacters(): void
    {
        self::assertSame('/dapr/pubsub/my%20ps/a%2Fb%3Ac', new Subscription('my ps', 'a/b:c')->route);
    }

    public function testABulkDeliveryHoldsAtLeastOneEvent(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BulkSubscribe(maxMessagesCount: 0);
    }
}
