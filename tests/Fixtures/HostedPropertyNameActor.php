<?php

declare(strict_types=1);

use Dapr\Actors\Actor;
use Dapr\Actors\ActorTrait;
use Dapr\Actors\Reminder;

/**
 * Uses `ActorTrait` and declares a property with a name the SDK once used inside the trait, with another type. The
 * trait keeps no such property, so the class composes. Kept in its own file: a trait that declared the property would
 * stop the file from loading, and only the test that uses this class would fail.
 */
#[\Dapr\Actors\Attributes\ActorInterface]
interface HostedPropertyNameActorApi
{
    public function own(): array;
}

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
