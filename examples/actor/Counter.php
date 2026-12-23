<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;

final class Counter extends AbstractActor implements CounterInterface
{
    public function __construct(
        string $id,
        private readonly CounterState $state,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'Counter';
    }

    #[\Override]
    public function increment(int $amount): int
    {
        return $this->state->count += $amount;
    }

    #[\Override]
    public function get(): int
    {
        return $this->state->count;
    }
}
