<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Dapr\Actors\AbstractActor;

final class Cart extends AbstractActor
{
    #[\Override]
    public function getType(): string
    {
        return 'ShoppingCart';
    }
}
