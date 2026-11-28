<?php

declare(strict_types=1);

namespace App\Actor;

use Dapr\Actors\AbstractActor;

class DemoActor extends AbstractActor implements DemoActorApi
{
    public DemoActorState $state;

    public function getType(): string
    {
        return 'DemoActor';
    }

    public function increment(): int
    {
        $this->state->counter++;
        $this->state->lastUpdated = date('c');
        return $this->state->counter;
    }

    public function getCounter(): int
    {
        return $this->state->counter;
    }

    public function reset(): void
    {
        $this->state->counter = 0;
        $this->state->lastUpdated = date('c');
    }

    public function remind(string $name, \Dapr\Actors\Reminder $reminder): void
    {
        $this->state->counter = 0;
        $this->state->lastUpdated = date('c');
    }
}
