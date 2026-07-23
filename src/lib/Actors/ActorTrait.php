<?php

declare(strict_types=1);


namespace Dapr\Actors;

use Dapr\Actors\Attributes\DaprType;
use Dapr\exceptions\DaprException;
use ReflectionClass;

/**
 * Trait Actor
 *
 * Implements most of IActor and provides access to timers and reminders.
 *
 * @package Dapr
 */
trait ActorTrait
{
    private \Dapr\Client\DaprClient $client;
    private ActorReference $reference;

    /**
     * Creates a reminder. These are persisted.
     *
     * @param Reminder $reminder The reminder to create
     *
     * @return bool True if successful
     * @throws DaprException
     */
    public function create_reminder(Reminder $reminder): bool
    {
        return $this->client->createActorReminder($this->_get_actor_reference(), $reminder);
    }

    /**
     * Get a reminder by name
     *
     * @param string $name The name of the reminder
     *
     * @return Reminder|null The reminder
     * @throws DaprException
     */
    public function get_reminder(string $name): null|Reminder
    {
        return $this->client->getActorReminder($this->_get_actor_reference(), $name);
    }

    /**
     * Delete a reminder
     *
     * @param string $name The name of the reminder to delete
     *
     * @return bool True if successful
     * @throws DaprException
     */
    public function delete_reminder(string $name): bool
    {
        return $this->client->deleteActorReminder($this->_get_actor_reference(), $name);
    }

    /**
     * Create a timer. These are not persisted.
     *
     * @param Timer $timer The timer to create
     *
     * @return bool True if successful
     * @throws DaprException
     */
    public function create_timer(Timer $timer): bool
    {
        return $this->client->createActorTimer($this->_get_actor_reference(), $timer);
    }

    /**
     * Delete a timer
     *
     * @param string $name The name of the timer
     *
     * @return bool True if successful
     * @throws DaprException
     */
    public function delete_timer(string $name): bool
    {
        return $this->client->deleteActorTimer($this->_get_actor_reference(), $name);
    }
}
