<?php

declare(strict_types=1);

use Dapr\Actors\Actor;

final class Counter extends Actor implements CounterInterface
{
    #[\Override]
    public function increment(int $amount): int
    {
        return $this->state(CounterState::class)->count += $amount;
    }

    #[\Override]
    public function get(): int
    {
        return $this->state(CounterState::class)->count;
    }
}
