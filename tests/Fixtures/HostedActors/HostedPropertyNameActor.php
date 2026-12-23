<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorTrait;
use Dapr\Actors\Reminder;
use DateInterval;

final class HostedPropertyNameActor implements Actor, HostedPropertyNameActorApi
{
    use ActorTrait;

    /** @var list<string> */
    private array $helperReferenceScope = ['the actor\'s own'];

    public function __construct(
        private string $id,
    ) {}

    #[\Override]
    public function getType(): string
    {
        return 'HostedPropertyName';
    }

    #[\Override]
    public function getId(): mixed
    {
        return $this->id;
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void {}

    #[\Override]
    public function onActivation(): void
    {
        $this->createReminder(new Reminder('wake', new DateInterval('PT1M'), data: null));
    }

    #[\Override]
    public function onDeactivation(): void {}

    /** @return list<string> */
    public function own(): array
    {
        return $this->helperReferenceScope;
    }
}
