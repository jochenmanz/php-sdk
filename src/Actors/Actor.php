<?php

declare(strict_types=1);

namespace Dapr\Actors;

/**
 * What every actor implements. Extend {@see AbstractActor} for the defaults.
 *
 *
 */
interface Actor
{
    public function getType(): string;

    public function getId(): mixed;

    /**
     * @param string $name The name of the reminder
     * @param Reminder $data The data from passed when the reminder was setup
     */
    function remind(string $name, Reminder $data): void;

    function onActivation(): void;

    function onDeactivation(): void;

    /**
     * @param string $name The name of the timer to delete
     *
     * @throws \Dapr\Exceptions\DaprException unless the sidecar answers 204
     */
    function deleteTimer(string $name): void;

    /**
     * @param Timer $timer
     *
     * @throws \Dapr\Exceptions\DaprException unless the sidecar answers 204
     */
    function createTimer(Timer $timer): void;

    /**
     * @param string $name The name of the reminder to delete
     *
     * @throws \Dapr\Exceptions\DaprException unless the sidecar answers 204
     */
    function deleteReminder(string $name): void;

    /**
     * @param string $name The name of the reminder
     *
     * @return Reminder|null Information about the reminder
     */
    function getReminder(string $name): ?Reminder;

    /**
     * @param Reminder $reminder
     *
     * @throws \Dapr\Exceptions\DaprException unless the sidecar answers 204
     */
    function createReminder(Reminder $reminder): void;
}
