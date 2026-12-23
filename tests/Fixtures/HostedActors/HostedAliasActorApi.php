<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedAliasActorApi
{
    public function put(string $value): void;

    public function timers(): void;
}
