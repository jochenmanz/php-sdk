<?php

declare(strict_types=1);

namespace Dapr\Mocks\ActorSchedule;

use Dapr\Actors\ActorState;

/**
 * Typed actor state used by {@see SeamActor} across Fiber schedule scenarios.
 */
final class SeamActorState extends ActorState
{
    public ?string $value = null;

    public ?string $secondary = null;

    public int $count = 0;
}
