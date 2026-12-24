<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ActorHelpers;

/**
 * The base class of an actor. Callers reach only the methods of interfaces that are marked with `#[ActorInterface]`.
 */
abstract class Actor
{
    use ActorHelpers;

    public function __construct(
        protected string $id,
    ) {}

    /**
     * The type that the actor is registered under.
     */
    public function getType(): string
    {
        return $this->getActorReference()->actorType;
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Dapr calls this when a reminder of this actor is due.
     */
    public function remind(string $name, Reminder $data): void {}

    /**
     * Runs before the first call that this object serves: before every call, unless the actors are kept in memory.
     */
    public function onActivation(): void {}

    /**
     * Runs when Dapr has not used the actor for a while.
     */
    public function onDeactivation(): void {}
}
