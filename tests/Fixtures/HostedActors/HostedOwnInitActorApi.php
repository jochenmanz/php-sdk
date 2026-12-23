<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedOwnInitActorApi
{
    public function ping(): string;
}
