<?php

declare(strict_types=1);

namespace App\Actor;

use Dapr\Actors\AbstractActor;

final class Cart extends AbstractActor implements CartInterface
{
    public function __construct(
        string $id,
        private readonly CartState $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'Cart';
    }

    #[\Override]
    public function add(string $item): void
    {
        $this->state->items = [...$this->state->items, $item]; // assign the whole list, or the change is not saved
    }

    #[\Override]
    public function items(): array
    {
        return $this->state->items;
    }

    #[\Override]
    public function clear(): void
    {
        $this->state->items = [];
    }
}
