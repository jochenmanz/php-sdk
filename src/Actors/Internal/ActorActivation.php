<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorState;
use Dapr\Actors\IActor;
use Dapr\Actors\IActorReference;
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

        $this->cacheOwner = $cacheOwner;
        if ($this->phase !== ActivationPhase::Failed) {
            $this->phase = ActivationPhase::DeactivationRequested;
        }
    }

    /**
     * States are shared by all turns on the activation, so this also discards what an enclosing turn wrote before.
     */
    public function rollBack(): void
    {
        foreach ($this->states as $state) {
            $state->rollBack();
        }
    }

    /**
     * A nested turn failed while an enclosing turn is still running on this activation. The states are rolled back, and
     * the activation is dropped when the outermost turn ends.
     */
    public function fail(): void
    {
        $this->phase = ActivationPhase::Failed;
    }

    /**
     * Whether the activation is dropped, and its cache cleared if a deactivation was requested, when the outermost turn
     * ends.
     */
    public function endsWithTheTurn(): bool
    {
        return $this->phase === ActivationPhase::DeactivationRequested || $this->phase === ActivationPhase::Failed;
    }

    /**
     * The outermost turn ended and nothing asked for a deactivation.
     */
    public function settle(): void
    {
        $this->phase = ActivationPhase::Idle;
    }
}
