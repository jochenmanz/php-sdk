<?php

declare(strict_types=1);

namespace Dapr\Actors;

/**
 * What every actor implements. Extend {@see AbstractActor} for the defaults.
 */
interface Actor
{
    public function getType(): string;

    public function getId(): mixed;

    function remind(string $name, Reminder $data): void;

    function onActivation(): void;

    function onDeactivation(): void;

    /**
     * @throws \Dapr\Exceptions\DaprException unless the sidecar answers 204
     */
    function deleteTimer(string $name): void;

    /**
     * @throws \Dapr\Exceptions\DaprException unless the sidecar answers 204
     */
    function createTimer(Timer $timer): void;

    /**
     * @throws \Dapr\Exceptions\DaprException unless the sidecar answers 204
     */
    function deleteReminder(string $name): void;

    function getReminder(string $name): ?Reminder;

    /**
     * @throws \Dapr\Exceptions\DaprException unless the sidecar answers 204
     */
    function createReminder(Reminder $reminder): void;
}
