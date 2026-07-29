<?php

declare(strict_types=1);

namespace App\Actor;

use Dapr\Actors\ActorState;

class DemoActorState extends ActorState
{
    public int $counter = 0;
    public string $lastUpdated = '';
}
