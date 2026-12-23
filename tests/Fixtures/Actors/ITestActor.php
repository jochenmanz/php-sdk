<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

#[\Dapr\Actors\Attributes\ActorInterface]
interface ITestActor
{
    public function aFunction($value): array;

    public function emptyFunc();
}
