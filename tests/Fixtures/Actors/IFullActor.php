<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;

/** Repeats the methods that an actor has from its base class. */
interface IFullActor
{
    public function getType(): string;

    public function getId(): string;

    public function remind(string $name, Reminder $data): void;

    public function onActivation(): void;

    public function onDeactivation(): void;

    public function deleteTimer(string $name): void;

    public function createTimer(Timer $timer): void;

    public function deleteReminder(string $name): void;

    public function getReminder(string $name): ?Reminder;

    public function createReminder(Reminder $reminder): void;

    public function count(?int $by = null): int;

    public function same(): self;

    public function reset(): void;
}
