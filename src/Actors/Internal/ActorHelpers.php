<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Handlers\ActorHandler;

/**
 * The timers and reminders of an actor, for the actor itself and for a proxy whose interface has the same methods.
 *
 * @internal
 */
trait ActorHelpers
{
    private ActorHandler $actorHandler;
    private ActorReference $reference;

    /**
     * Connects the actor to a sidecar. The SDK does this for a hosted actor; in a test, pass `$sidecar->client()->actor`.
     */
    public function init(ActorHandler $actorHandler, ActorReference $reference): void
    {
        $this->actorHandler = $actorHandler;
        $this->reference = $reference;
    }

    /**
     * @internal
     *
     * Returns the actor reference targeted by timer and reminder helpers: the activation's inbound reference, or the
     * one passed to {@see init()}.
     */
    protected function getActorReference(): ActorReference
    {
        return $this->reference;
    }

    public function createReminder(Reminder $reminder): void
    {
        $this->actorHandler->createReminder($this->getActorReference(), $reminder);
    }

    public function getReminder(string $name): ?Reminder
    {
        return $this->actorHandler->getReminder($this->getActorReference(), $name);
    }

    /**
     * @return list<Reminder>
     */
    public function listReminders(): array
    {
        return $this->actorHandler->listReminders($this->getActorReference());
    }

    public function deleteReminder(string $name): void
    {
        $this->actorHandler->deleteReminder($this->getActorReference(), $name);
    }

    public function createTimer(Timer $timer): void
    {
        $this->actorHandler->createTimer($this->getActorReference(), $timer);
    }

    public function getTimer(string $name): ?Timer
    {
        return $this->actorHandler->getTimer($this->getActorReference(), $name);
    }

    /**
     * @return list<Timer>
     */
    public function listTimers(): array
    {
        return $this->actorHandler->listTimers($this->getActorReference());
    }

    public function deleteTimer(string $name): void
    {
        $this->actorHandler->deleteTimer($this->getActorReference(), $name);
    }
}
