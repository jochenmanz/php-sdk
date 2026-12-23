<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

#[\Dapr\Actors\Attributes\ActorInterface]
interface SymfonyBridgeActorApi
{
    public function run(): string;
}
