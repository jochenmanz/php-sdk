<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedOverriddenInitActorApi
{
    public function helpersBound(): bool;
}
