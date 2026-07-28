<?php

declare(strict_types=1);

namespace Dapr\Actors;

abstract class Actor implements IActor
{
    use ActorTrait;

    public function __construct(
        protected string $id,
    ) {}

    #[\Override]
    public function getId(): mixed
    {
        return $this->id;
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void
    {
    }

    #[\Override]
    public function onActivation(): void
    {
    }

    #[\Override]
    public function onDeactivation(): void
    {
    }
}
