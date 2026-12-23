<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\Actor;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;

final class HostedOwnInitActor implements Actor, HostedOwnInitActorApi
{
    public static int $inits = 0;

    public function __construct(
        private string $id,
    ) {}

    public function init(mixed ...$anything): void
    {
        ++self::$inits;
    }

    #[\Override]
    public function getType(): string
    {
        return 'HostedOwnInit';
    }

    #[\Override]
    public function getId(): mixed
    {
        return $this->id;
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void {}

    #[\Override]
    public function onActivation(): void {}

    #[\Override]
    public function onDeactivation(): void {}

    #[\Override]
    public function deleteTimer(string $name): void {}

    #[\Override]
    public function createTimer(Timer $timer): void {}

    #[\Override]
    public function deleteReminder(string $name): void {}

    #[\Override]
    public function getReminder(string $name): ?Reminder
    {
        return null;
    }

    #[\Override]
    public function createReminder(Reminder $reminder): void {}

    public function ping(): string
    {
        return 'pong';
    }
}
