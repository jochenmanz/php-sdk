<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

#[\Dapr\Actors\Attributes\ActorInterface]
interface CounterApi
{
    public function run(): string;
}
