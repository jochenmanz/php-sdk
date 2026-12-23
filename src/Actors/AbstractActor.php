<?php

declare(strict_types=1);

namespace Dapr\Actors;

abstract class AbstractActor implements Actor
{
    use ActorTrait;

    public function __construct(
        protected string $id,
    ) {}

    /**
     * The type that the actor is registered under.
     */
    #[\Override]
    public function getType(): string
    {
        return $this->getActorReference()->getActorType();
    }

    /**
     * @return string
     */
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
}
