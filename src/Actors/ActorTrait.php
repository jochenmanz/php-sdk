<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\DaprException;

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
     * The type and id the helpers address: the inbound reference of this activation, or the reference given to
     * {@see init()}.
     */
    protected function getActorReference(): ActorReference
    {
        return $this->reference;
    }

    /**
     * @param Reminder $reminder The reminder to create
     *
     * @throws DaprException
     */
    public function createReminder(Reminder $reminder): void
    {
        $this->actorHandler->createActorReminder($this->getActorReference(), $reminder);
    }

    /**
     * @param string $name The name of the reminder
     *
     * @return Reminder|null The reminder
     * @throws DaprException
     */
    public function getReminder(string $name): ?Reminder
    {
        return $this->actorHandler->getActorReminder($this->getActorReference(), $name);
    }

    /**
     * @param string $name The name of the reminder to delete
     *
     * @throws DaprException
     */
    public function deleteReminder(string $name): void
    {
        $this->actorHandler->deleteActorReminder($this->getActorReference(), $name);
    }

    /**
     * @param Timer $timer The timer to create
     *
     * @throws DaprException
     */
    public function createTimer(Timer $timer): void
    {
        $this->actorHandler->createActorTimer($this->getActorReference(), $timer);
    }

    /**
     * @param string $name The name of the timer
     *
     * @throws DaprException
     */
    public function deleteTimer(string $name): void
    {
        $this->actorHandler->deleteActorTimer($this->getActorReference(), $name);
    }
}
