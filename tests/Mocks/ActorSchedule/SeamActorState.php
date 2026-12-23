<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Dapr\Actors\ActorState;

final class SeamActorState extends ActorState
{
    public ?string $value = null;

    public ?string $secondary = null;

    public int $count = 0;
}
