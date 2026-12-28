<?php

declare(strict_types=1);

namespace Dapr\Tests\PubSub;

use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class SubscriptionTest extends TestCase
{
    public function testTheDefaultRouteIsAPathEvenIfTheNamesHoldSpecialCharacters(): void
    {
        self::assertSame('/dapr/pubsub/my%20ps/a%2Fb%3Ac', new Subscription('my ps', 'a/b:c')->route);
    }

    #[TestWith([0, 1])]
    #[TestWith([1, 0])]
    public function testABulkDeliveryHoldsAtLeastOneEventAndWaitsForIt(int $count, int $milliseconds): void
    {
        self::assertSame(1, new BulkSubscribe(1, 1)->maxMessagesCount);
        $this->expectException(InvalidArgumentException::class);

        new BulkSubscribe($count, $milliseconds);
    }
}
