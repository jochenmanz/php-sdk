<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\IActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\IActor;
use Dapr\exceptions\IllegalStateTransition;

/**
 * One activated actor with its states, and the turns running on it.
 *
 * Turns can nest when a reentrant actor call arrives while a turn waits on a Fiber, so the activation counts them and
 * only the outermost turn commits.
 *
 * @internal
 */
final class ActorActivation
{
    public private(set) ActivationPhase $phase = ActivationPhase::Idle;

    /** The actor's own reference, whose cache the deactivation clears. */
    public private(set) ?IActorReference $cacheOwner = null;

    private int $turns = 0;

    /**
     * @param array<string, ActorState> $states
     */
    public function __construct(
        public readonly IActor $actor,
        public readonly array $states,
    ) {}

    public function enterTurn(): void
    {
        ++$this->turns;
        if ($this->phase === ActivationPhase::Idle) {
            $this->phase = ActivationPhase::InTurn;
        }
    }

    /**
     * @return bool Whether this was the outermost turn
     */
    public function leaveTurn(): bool
    {
        return --$this->turns === 0;
    }

    /**
     * Deactivate when the outermost turn ends, after it committed: nothing may write the cache again by then.
     *
     * @throws IllegalStateTransition Outside a turn, where the actor is deactivated at once instead
     */
    public function requestDeactivation(IActorReference $cacheOwner): void
    {
        if ($this->phase === ActivationPhase::Idle) {
            throw IllegalStateTransition::of($this, $this->phase, 'requestDeactivation');
        }

        $this->phase = ActivationPhase::DeactivationRequested;
        $this->cacheOwner = $cacheOwner;
    }

    public function isDeactivationRequested(): bool
    {
        return $this->phase === ActivationPhase::DeactivationRequested;
    }

    /**
     * The outermost turn ended and nothing asked for a deactivation.
     */
    public function settle(): void
    {
        $this->phase = ActivationPhase::Idle;
    }
}
