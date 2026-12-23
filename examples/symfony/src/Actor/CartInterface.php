<?php

declare(strict_types=1);

namespace App\Actor;

use Dapr\Actors\Attributes\ActorInterface;

#[ActorInterface]
interface CartInterface
{
    public function add(string $item): void;

    /** @return list<string> */
    public function items(): array;

    public function clear(): void;
}
