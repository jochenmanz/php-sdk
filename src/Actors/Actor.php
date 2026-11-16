<?php

declare(strict_types=1);

namespace Dapr\Actors;

/**
 * What every actor implements. Extend {@see AbstractActor} for the defaults.
 *
 *
 * @package Dapr
 */
interface Actor
{
    /**
     * Return the Dapr actor type name (e.g. 'SimpleActor').
     */
    public function getType(): string;

    /**
     * Return the ID of the actor, passed via the constructor.
     */
    public function getId(): mixed;

    /**
     * Handle a reminder
     *
     * @param string $name The name of the reminder
     * @param Reminder $data The data from passed when the reminder was setup
     */
    function remind(string $name, Reminder $data): void;

    /**
     * Called when the actor is activated
     */
    function onActivation(): void;

    /**
     * Called when the actor is deactivated
     */
    function onDeactivation(): void;

    /**
     * Deletes a timer
     *
     * @param string $name The name of the timer to delete
     *
     * @return bool
     */
    function deleteTimer(string $name): bool;

    /**
     * Creates a new timer, which lasts until the actor is deactivated.
     *
     * @param Timer $timer
     *
     * @return bool
     */
    function createTimer(Timer $timer): bool;

    /**
     * Deletes a reminder
     *
     * @param string $name The name of the reminder to delete
     *
     * @return bool Whether the deletion was successful
     */
    function deleteReminder(string $name): bool;

    /**
     * Get a reminder by name
     *
     * @param string $name The name of the reminder
     *
     * @return Reminder|null Information about the reminder
     */
    function getReminder(string $name): ?Reminder;

    /**
     * Create a new reminder that will wake up the actor.
     *
     * @param Reminder $reminder
     *
     * @return bool Whether the reminder was successfully created
     */
    function createReminder(Reminder $reminder): bool;
}
