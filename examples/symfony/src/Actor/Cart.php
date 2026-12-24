<?php

declare(strict_types=1);

namespace App\Actor;

use Dapr\Actors\Actor;

final class Cart extends Actor implements CartInterface
{
    #[\Override]
    public function add(string $item): void
    {
        $this->state(CartState::class)->items = [...$this->state(CartState::class)->items, $item]; // assign the whole list, or the change is not saved
    }

    #[\Override]
    public function items(): array
    {
        return $this->state(CartState::class)->items;
    }

    #[\Override]
    public function clear(): void
    {
        $this->state(CartState::class)->items = [];
    }
}
