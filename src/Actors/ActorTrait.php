<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\HelperReferences;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\DaprException;

/**
 * Trait Actor
 *
 * Implements most of Actor and provides access to timers and reminders.
 *
 * @package Dapr
 */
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
     * The type and id the helpers address: those of the activation or turn the hosted runtime runs on this instance in
     * the current Fiber, which can differ by Fiber when an object factory hands one instance to several activations,
     * or else the reference given to {@see init()}.
     */
    protected function getActorReference(): ActorReference
    {
        return HelperReferences::current($this) ?? $this->reference;
    }

    /**
     * Creates a reminder. These are persisted.
     *
     * @param Reminder $reminder The reminder to create
     *
     * @return bool True if successful
     * @throws DaprException
     */
    public function createReminder(Reminder $reminder): bool
    {
        return $this->actorHandler->createActorReminder($this->getActorReference(), $reminder);
    }

    /**
     * Get a reminder by name
     *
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
     * Delete a reminder
     *
     * @param string $name The name of the reminder to delete
     *
     * @return bool True if successful
     * @throws DaprException
     */
    public function deleteReminder(string $name): bool
    {
        return $this->actorHandler->deleteActorReminder($this->getActorReference(), $name);
    }

    /**
     * Create a timer. These are not persisted.
     *
     * @param Timer $timer The timer to create
     *
     * @return bool True if successful
     * @throws DaprException
     */
    public function createTimer(Timer $timer): bool
    {
        return $this->actorHandler->createActorTimer($this->getActorReference(), $timer);
    }

    /**
     * Delete a timer
     *
     * @param string $name The name of the timer
     *
     * @return bool True if successful
     * @throws DaprException
     */
    public function deleteTimer(string $name): bool
    {
        return $this->actorHandler->deleteActorTimer($this->getActorReference(), $name);
    }
}
