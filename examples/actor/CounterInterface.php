<?php

declare(strict_types=1);

use Dapr\Actors\Attributes\ActorInterface;

#[ActorInterface]
interface CounterInterface
{
    public function increment(int $amount): int;

    public function get(): int;
}
