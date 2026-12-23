<?php

declare(strict_types=1);

use Dapr\Actors\ActorState;

final class CounterState extends ActorState
{
    public int $count = 0;
}
