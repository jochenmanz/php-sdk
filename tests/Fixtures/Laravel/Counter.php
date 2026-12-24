<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Dapr\Actors\Actor;

final class Counter extends Actor implements CounterApi
{
    #[\Override]
    public function getType(): string
    {
        return 'Bridge';
    }

    public function run(): string
    {
        return $this->getId();
    }
}
