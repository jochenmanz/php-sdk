<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\ActorState;

final class HostedAliasState extends ActorState
{
    public ?string $value = null;
}
