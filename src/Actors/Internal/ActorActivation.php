<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Exceptions\IllegalStateTransition;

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

    /** Set once a deactivation was requested: the reference whose cache is cleared when the activation is dropped. */
    public private(set) ?ActorReference $cacheOwner = null;

    /**
     * Set once the outermost turn left, while it commits and the activation is kept or dropped. No turn may begin
     * then: the commit resets the shared states once the sidecar accepted it, and a dropped activation never commits
     * again, so the writes of a turn that began meanwhile would be lost while it reports success.
     */
    public private(set) bool $ending = false;

    private int $turns = 0;

    /**
     * @param ActorReference $reference The type and id the sidecar activated the actor under. Its states and cache
     *                                  belong to this identity, which can be an alias of the type the class declares.
     * @param array<string, ActorState> $states
     */
    public function __construct(
        public readonly Actor $actor,
        public readonly ActorReference $reference,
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
        if (--$this->turns !== 0) {
            return false;
        }

        $this->ending = true;

        return true;
    }

    /**
     * Deactivate when the outermost turn ends, after it committed: nothing may write the cache again by then.
     *
     * @throws IllegalStateTransition Outside a turn, where the actor is deactivated at once instead
     */
    public function requestDeactivation(): void
    {
        if ($this->phase === ActivationPhase::Idle) {
            throw IllegalStateTransition::of($this, $this->phase, 'requestDeactivation');
        }

        $this->phase = ActivationPhase::DeactivationRequested;
        $this->cacheOwner = $this->reference;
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
     * The outermost turn committed and nothing asked for a deactivation, so the activation takes turns again.
     */
    public function settle(): void
    {
        $this->phase = ActivationPhase::Idle;
        $this->ending = false;
    }
}
