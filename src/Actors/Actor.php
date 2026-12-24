<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ActorHelpers;
use Dapr\Actors\Internal\ActorStates;

/**
 * The base class of an actor. Callers reach only the methods of interfaces that are marked with `#[ActorInterface]`.
 */
abstract class Actor
{
    use ActorHelpers;

    private ActorStates $states;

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

    /**
     * Loads a part of the actor's state, and returns the same object for the rest of the call. Its changes are saved when the
     * call returns, together with those of all other parts. If the call throws, nothing is saved.
     *
     * @template T of object
     *
     * @param class-string<T> $class its public properties are the keys
     *
     * @return T
     *
     * @throws \InvalidArgumentException when the class cannot hold state, shares a key with another class of this
     *                                   actor, or a stored value does not fit its property
     * @throws \Dapr\Exceptions\DaprException when the state cannot be read
     */
    protected function state(string $class): object
    {
        if (!isset($this->actorHandler)) {
            throw new \LogicException('An actor has no state in its constructor. In a test, call init() first');
        }

        return ($this->states ??= new ActorStates($this->actorHandler, $this->reference))->get($class);
    }

    /**
     * Saves the changes now, for example before a call that may come back to this actor. They stay, even if the call throws
     * later.
     *
     * @throws \Dapr\Exceptions\DaprException when the sidecar does not confirm the changes
     */
    protected function saveState(): void
    {
        if (isset($this->states)) {
            $this->states->save();
        }
    }

    /**
     * Gives the state objects the values that were saved last.
     */
    protected function rollBack(): void
    {
        if (isset($this->states)) {
            $this->states->rollBack();
        }
    }
}
