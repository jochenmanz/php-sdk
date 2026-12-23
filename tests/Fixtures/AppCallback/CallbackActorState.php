<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Dapr\Actors\ActorState;

class CallbackActorState extends ActorState
{
    public int $count = 0;
}
