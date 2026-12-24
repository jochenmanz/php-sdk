<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Dapr\Actors\Actor;

final class Cart extends Actor
{
    #[\Override]
    public function getType(): string
    {
        return 'ShoppingCart';
    }
}
