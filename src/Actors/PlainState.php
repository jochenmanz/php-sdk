<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\PlainStates;

/**
 * EXPERIMENT, see EXPERIMENT.md. Gives an actor state objects of ordinary classes.
 */
trait PlainState
{
    private PlainStates $plainStates;

    /** @internal */
    public function bindPlainStates(PlainStates $states): void
    {
        $this->plainStates = $states;
    }

    /**
     * Loads the state, or returns the object that this actor has already loaded. Its changes are saved when the call returns.
     *
     * @template T of object
     *
     * @param class-string<T> $class its public properties are the keys
     *
     * @return T
     */
    protected function state(string $class): object
    {
        return $this->plainStates->get($class);
    }

    /** Saves the changes before the call returns. */
    protected function saveState(): void
    {
        $this->plainStates->saveState();
    }

    /** Gives every state object the values that were saved last. */
    protected function rollBack(): void
    {
        $this->plainStates->rollBack();
        $this->plainStates->refresh();
    }
}
