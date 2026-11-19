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
 * only the outermost turn commits. Once it left, no turn may begin until the activation is kept or gone: the commit
 * resets the shared states once the sidecar accepted it, and a dropped activation never commits again, so the writes
 * of a turn that began meanwhile would be lost while it reports success.
 *
 * @internal
 */
final class ActorActivation
{
    public private(set) ActivationPhase $phase = ActivationPhase::Idle;

    /** Set once a deactivation was requested: the reference whose cache is cleared when the activation retires. */
    public private(set) ?ActorReference $cacheOwner = null;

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

    /** Whether a turn may begin, or a deactivation start: not from the moment the outermost turn left. */
    public function admitsTurns(): bool
    {
        return !in_array(
            $this->phase,
            [ActivationPhase::Committing, ActivationPhase::Ending, ActivationPhase::Retiring],
            true,
        );
    }

    /** @throws IllegalStateTransition Once the outermost turn left: the runtime refuses the turn before */
    public function enterTurn(): void
    {
        if (!$this->admitsTurns()) {
            throw IllegalStateTransition::of($this, $this->phase, 'enterTurn');
        }

        ++$this->turns;
        if ($this->phase === ActivationPhase::Idle) {
            $this->phase = ActivationPhase::InTurn;
        }
    }

    /**
     * @return bool Whether this was the outermost turn
     *
     * @throws IllegalStateTransition When no turn runs. The count and the phase stay as they were.
     */
    public function leaveTurn(): bool
    {
        // Checked before the count changes, so a refused call leaves it as it was.
        $outermost = $this->turns === 1;
        $this->phase = match (true) {
            $this->turns === 0 => throw IllegalStateTransition::of($this, $this->phase, 'leaveTurn'),
            !$outermost => $this->phase,
            $this->phase === ActivationPhase::InTurn => ActivationPhase::Committing,
            $this->phase === ActivationPhase::DeactivationRequested,
            $this->phase === ActivationPhase::Failed,
                => ActivationPhase::Ending,
            default => throw IllegalStateTransition::of($this, $this->phase, 'leaveTurn'),
        };
        --$this->turns;

        return $outermost;
    }

    /**
     * Deactivate when the outermost turn ended, after it committed: nothing may write the cache again by then. Also
     * accepted while that turn commits or rolls back, before the activation is kept or dropped.
     *
     * @throws IllegalStateTransition Outside a turn, where the actor is deactivated at once instead, and once retiring
     */
    public function requestDeactivation(): void
    {
        $this->phase = match ($this->phase) {
            ActivationPhase::InTurn, ActivationPhase::DeactivationRequested => ActivationPhase::DeactivationRequested,
            ActivationPhase::Failed => ActivationPhase::Failed,
            ActivationPhase::Committing, ActivationPhase::Ending => ActivationPhase::Ending,
            default => throw IllegalStateTransition::of($this, $this->phase, 'requestDeactivation'),
        };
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
     * A turn failed, or the outermost turn's commit did. The activation is dropped once the outermost turn ended; a
     * deactivation that was requested still happens.
     */
    public function fail(): void
    {
        $this->phase = match ($this->phase) {
            ActivationPhase::InTurn,
            ActivationPhase::DeactivationRequested,
            ActivationPhase::Failed,
                => ActivationPhase::Failed,
            ActivationPhase::Committing, ActivationPhase::Ending => ActivationPhase::Ending,
            default => throw IllegalStateTransition::of($this, $this->phase, 'fail'),
        };
    }

    /**
     * The outermost turn committed and nothing asked for a deactivation, so the activation takes turns again.
     */
    public function settle(): void
    {
        if ($this->phase !== ActivationPhase::Committing) {
            throw IllegalStateTransition::of($this, $this->phase, 'settle');
        }

        $this->phase = ActivationPhase::Idle;
    }

    /**
     * The activation is dropped: after its outermost turn ended, or, from idle, because it is deactivated outside any
     * turn, which clears its cache too.
     */
    public function retire(): void
    {
        $this->cacheOwner = match ($this->phase) {
            ActivationPhase::Idle => $this->reference,
            ActivationPhase::Ending => $this->cacheOwner,
            default => throw IllegalStateTransition::of($this, $this->phase, 'retire'),
        };
        $this->phase = ActivationPhase::Retiring;
    }
}
