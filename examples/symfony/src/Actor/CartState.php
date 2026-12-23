<?php

declare(strict_types=1);

namespace App\Actor;

use Dapr\Actors\ActorState;

final class CartState extends ActorState
{
    /** @var list<string> */
    public array $items = [];
}
