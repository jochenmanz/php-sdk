<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Client\Handlers\ActorHandler;

trait ActorTrait
{
    private \Dapr\Client\Handlers\ActorHandler $actorHandler;
    private ActorReference $reference;

    public function init(ActorHandler $actorHandler, ActorReference $reference): void
    {
        $this->actorHandler = $actorHandler;
        $this->reference = $reference;
    }

    /**
     * Returns the actor reference targeted by timer and reminder helpers: the activation's inbound reference, or the
     * one passed to {@see init()}.
     */
    protected function getActorReference(): ActorReference
    {
        return $this->reference;
    }

    public function createReminder(Reminder $reminder): void
    {
        $this->actorHandler->createActorReminder($this->getActorReference(), $reminder);
    }

    public function getReminder(string $name): ?Reminder
    {
        return $this->actorHandler->getActorReminder($this->getActorReference(), $name);
    }

    /**
     * @return list<Reminder>
     */
    public function listReminders(): array
    {
        return $this->actorHandler->listActorReminders($this->getActorReference());
    }

    public function deleteReminder(string $name): void
    {
        $this->actorHandler->deleteActorReminder($this->getActorReference(), $name);
    }

    public function createTimer(Timer $timer): void
    {
        $this->actorHandler->createActorTimer($this->getActorReference(), $timer);
    }

    public function getTimer(string $name): ?Timer
    {
        return $this->actorHandler->getActorTimer($this->getActorReference(), $name);
    }

    /**
     * @return list<Timer>
     */
    public function listTimers(): array
    {
        return $this->actorHandler->listActorTimers($this->getActorReference());
    }

    public function deleteTimer(string $name): void
    {
        $this->actorHandler->deleteActorTimer($this->getActorReference(), $name);
    }
}
