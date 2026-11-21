<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\IllegalStateTransition;
use JsonException;
use WeakMap;

/**
 * Pure synchronous state machine owning per-key actor lifecycle slots, instance-to-key bindings, and dirty-cache
 * tracking. Performs no I/O, reflection, logging, or Fiber suspension.
 *
 * @internal
 */
// @mago-expect lint:too-many-methods — complete transition table, unwind exits, and read-only inspection for one ledger
// @mago-expect lint:cyclomatic-complexity — cohesive single-key transition table covering all six slot variants
// @mago-expect lint:kan-defect — single authoritative ownership ledger replaces four distributed maps
final class KeyLedger
{
    /** @var array<string, Activating|Active|RollingBackNested|Settling|Clearing|Evicting> */
    private array $slots = [];

    /** @var WeakMap<Actor, string> */
    private WeakMap $byInstance;

    /** @var WeakMap<Actor, array{reference: ActorReference, stepId: int}> */
    private WeakMap $unheldDeactivating;

    /** @var array<string, true> */
    private array $dirty = [];

    private int $nextGen = 1;

    private int $nextTurnId = 1;

    private int $nextStepId = 1;

    public function __construct()
    {
        $this->byInstance = new WeakMap();
        $this->unheldDeactivating = new WeakMap();
    }

    /**
     * Canonical ledger key for an actor reference.
     *
     * @throws JsonException When the actor type or id is not valid UTF-8
     */
    public static function keyOf(ActorReference $reference): string
    {
        return json_encode([$reference->getActorType(), $reference->getActorId()], JSON_THROW_ON_ERROR);
    }

    /**
     * Admits a regular turn on `$reference`, starting activation if vacant or joining an `Active` slot.
     *
     * @throws JsonException When `$reference` cannot be encoded as a canonical key
     * @throws ActorBusy When the key is in an exclusive phase
     */
    public function admitTurn(ActorReference $reference): ActivationTicket|TurnTicket
    {
        $key = self::keyOf($reference);
        $slot = $this->slots[$key] ?? null;

        if ($slot === null) {
            return $this->startActivation($key, $reference);
        }

        if ($slot instanceof Active) {
            return $this->enterRegularTurn($key, $slot);
        }

        throw new ActorBusy($reference);
    }

    /**
     * Records that pre-activation cache clearing succeeded for a dirty key.
     *
     * @throws IllegalStateTransition When the ticket is stale or pre-activation clearing was not required/already done
     */
    public function markPreActivationCleared(ActivationTicket $ticket): void
    {
        $slot = $this->requireActivating($ticket, 'markPreActivationCleared');
        if (!$slot->clearFirst || $slot->preActivationCleared) {
            throw IllegalStateTransition::of($this, $this->slotName($slot), 'markPreActivationCleared');
        }

        unset($this->dirty[$ticket->key]);
        $this->slots[$ticket->key] = new Activating(
            gen: $slot->gen,
            reference: $slot->reference,
            clearFirst: $slot->clearFirst,
            actor: $slot->actor,
            preActivationCleared: true,
            statesResolved: $slot->statesResolved,
            deferredClear: $slot->deferredClear,
        );
    }

    /**
     * Binds `$actor` to the activating slot if no live slot already holds it (D1).
     *
     * @return ?string Existing holder's canonical key when `$actor` is already live elsewhere, or `null` on success
     *
     * @throws IllegalStateTransition When the ticket is stale or an actor was already bound to this activation
     */
    public function bindInstance(ActivationTicket $ticket, Actor $actor): ?string
    {
        $slot = $this->requireActivating($ticket, 'bindInstance');
        if ($slot->actor !== null) {
            throw IllegalStateTransition::of($this, $this->slotName($slot), 'bindInstance');
        }

        if ($this->byInstance->offsetExists($actor)) {
            return $this->byInstance[$actor];
        }

        if ($this->unheldDeactivating->offsetExists($actor)) {
            return self::keyOf($this->unheldDeactivating[$actor]['reference']);
        }

        $this->byInstance[$actor] = $ticket->key;
        $this->slots[$ticket->key] = new Activating(
            gen: $slot->gen,
            reference: $slot->reference,
            clearFirst: $slot->clearFirst,
            actor: $actor,
            preActivationCleared: $slot->preActivationCleared,
            statesResolved: $slot->statesResolved,
            deferredClear: $slot->deferredClear,
        );

        return null;
    }

    /**
     * Marks that state cache construction has started during activation so failure or unwind clears or dirties the key.
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function markStatesResolved(ActivationTicket $ticket): void
    {
        $slot = $this->requireActivating($ticket, 'markStatesResolved');
        $this->slots[$ticket->key] = new Activating(
            gen: $slot->gen,
            reference: $slot->reference,
            clearFirst: $slot->clearFirst,
            actor: $slot->actor,
            preActivationCleared: $slot->preActivationCleared,
            statesResolved: true,
            deferredClear: $slot->deferredClear,
        );
    }

    /**
     * Completes activation and transitions the slot to `Active(turns: 1)`.
     *
     * @param array<string, ActorState> $states
     *
     * @throws IllegalStateTransition When the ticket is stale, `$actor` is not bound, or required clearing did not run
     */
    public function succeedActivation(ActivationTicket $ticket, Actor $actor, array $states): TurnTicket
    {
        $slot = $this->requireActivating($ticket, 'succeedActivation');
        if ($slot->actor !== $actor || $slot->clearFirst && !$slot->preActivationCleared) {
            throw IllegalStateTransition::of($this, $this->slotName($slot), 'succeedActivation');
        }

        unset($this->dirty[$ticket->key]);
        $turnId = $this->nextTurnId++;

        $this->slots[$ticket->key] = new Active(
            gen: $slot->gen,
            reference: $slot->reference,
            actor: $actor,
            states: $states,
            turns: 1,
            retention: Retention::Keep,
            hookCalled: false,
            openTurns: [$turnId => true],
        );

        return new TurnTicket(
            key: $ticket->key,
            gen: $slot->gen,
            turnId: $turnId,
            reference: $slot->reference,
            actor: $actor,
            isDeactivationTurn: false,
            warnDeferredCollision: $slot->deferredClear,
        );
    }

    /**
     * Fails an in-progress activation, either transitioning to `Clearing` or vacating the slot.
     *
     * @param array<string, ActorState> $states
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function failActivation(ActivationTicket $ticket, array $states = []): ?ClearTicket
    {
        $slot = $this->requireActivating($ticket, 'failActivation');
        if ($slot->clearFirst && !$slot->preActivationCleared) {
            $this->vacateFailedActivation($ticket->key, $slot, markDirty: true);

            return null;
        }

        if ($slot->deferredClear || $states !== [] && $slot->preActivationCleared) {
            return $this->transitionToClearing($ticket->key, $slot->gen, $slot->reference, $slot->actor);
        }

        $this->vacateFailedActivation($ticket->key, $slot, markDirty: $slot->statesResolved || $states !== []);

        return null;
    }

    /**
     * Claims the single `onDeactivation()` hook execution for an active generation (D3).
     *
     * @throws IllegalStateTransition When the ticket is stale or already closed
     */
    public function claimDeactivationHook(TurnTicket $ticket): bool
    {
        $slot = $this->requireOpenTurnSlot($ticket, 'claimDeactivationHook');
        if (!$slot instanceof Active || !$slot->retention->atLeast(Retention::Clear) || $slot->hookCalled) {
            return false;
        }

        $this->slots[$ticket->key] = new Active(
            gen: $slot->gen,
            reference: $slot->reference,
            actor: $slot->actor,
            states: $slot->states,
            turns: $slot->turns,
            retention: $slot->retention,
            hookCalled: true,
            openTurns: $slot->openTurns,
        );

        return true;
    }

    /**
     * Exits an open turn normally or with an exception.
     *
     * @throws IllegalStateTransition When the ticket is stale or already closed
     */
    public function leaveTurn(
        TurnTicket $ticket,
        TurnExit $exit,
    ): SharedTurn|PoisonedTurn|NestedRollbackTicket|SettleTicket {
        $slot = $this->requireOpenTurnSlot($ticket, 'leaveTurn');
        $openTurns = $slot->openTurns;
        unset($openTurns[$ticket->turnId]);
        $remaining = $slot->turns - 1;

        if ($slot instanceof RollingBackNested) {
            $this->dirty[$ticket->key] = true;
            $this->slots[$ticket->key] = new RollingBackNested(
                gen: $slot->gen,
                reference: $slot->reference,
                actor: $slot->actor,
                states: $slot->states,
                turns: $remaining,
                retention: $slot->retention->raise(Retention::Poison),
                hookCalled: $slot->hookCalled,
                openTurns: $openTurns,
                stepId: $slot->stepId,
            );

            return new PoisonedTurn();
        }

        if ($remaining > 0) {
            return $this->leaveNestedTurn($ticket->key, $slot, $exit, $remaining, $openTurns);
        }

        return $this->leaveOutermostTurn($ticket->key, $slot, $exit);
    }

    /**
     * Completes an exclusive nested rollback and either returns to `Active` or transitions to `Settling(RollBack)`.
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    // @mago-expect lint:no-boolean-flag-parameter — spec-defined outcome flag for the finish transition
    public function finishNestedRollback(NestedRollbackTicket $ticket, bool $ok): ?SettleTicket
    {
        $slot = $this->matchingRollingBack($ticket);
        if ($slot === null) {
            throw IllegalStateTransition::of(
                $this,
                $this->slotName($this->slots[$ticket->key] ?? null),
                'finishNestedRollback',
            );
        }

        $retention = $ok ? $slot->retention : $slot->retention->raise(Retention::Poison);
        if (!$ok) {
            $this->dirty[$ticket->key] = true;
        }

        if ($slot->turns > 0) {
            $this->slots[$ticket->key] = new Active(
                gen: $slot->gen,
                reference: $slot->reference,
                actor: $slot->actor,
                states: $slot->states,
                turns: $slot->turns,
                retention: $retention,
                hookCalled: $slot->hookCalled,
                openTurns: $slot->openTurns,
            );

            return null;
        }

        return $this->transitionToSettling(
            $ticket->key,
            $slot->gen,
            $slot->reference,
            $slot->actor,
            $slot->states,
            SettleOp::RollBack,
            $retention->raise(Retention::Poison),
        );
    }

    /**
     * Completes outermost settlement, returning to idle `Active`, transitioning to `Clearing`, or vacating the slot.
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function finishSettle(SettleTicket $ticket, bool $ok, bool $cacheClean = true): ?ClearTicket
    {
        $slot = $this->matchingSettling($ticket);
        if ($slot === null) {
            throw IllegalStateTransition::of(
                $this,
                $this->slotName($this->slots[$ticket->key] ?? null),
                'finishSettle',
            );
        }

        if ($slot->op === SettleOp::Commit) {
            return $this->finishCommitSettle($ticket->key, $slot, $ok, $cacheClean);
        }

        return $this->finishRollBackSettle($ticket->key, $slot, $ok);
    }

    /**
     * Completes cache clearing for a retiring or failed activation and vacates the slot.
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function finishClear(ClearTicket $ticket, bool $ok): void
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Clearing || $slot->gen !== $ticket->gen) {
            throw IllegalStateTransition::of($this, $this->slotName($slot), 'finishClear');
        }

        if ($slot->actor !== null) {
            unset($this->byInstance[$slot->actor]);
        }
        unset($this->slots[$ticket->key]);
        $this->updateDirty($ticket->key, $ok);
    }

    /**
     * Starts deactivation for an `Actor` instance (`ActorRuntime::deactivateActor()`).
     *
     * @throws JsonException When `$fallbackReference` cannot be encoded as a canonical key
     * @throws ActorBusy When the instance's owned slot or the vacant fallback key's `Evicting` slot is exclusive
     */
    public function beginDeactivateInstance(
        Actor $actor,
        ActorReference $fallbackReference,
    ): TurnTicket|EvictTicket|UnheldLiveCollision {
        if ($this->byInstance->offsetExists($actor)) {
            return $this->beginDeactivateHeldInstance($this->byInstance[$actor]);
        }

        return $this->beginDeactivateUnheldInstance($actor, $fallbackReference);
    }

    private function beginDeactivateHeldInstance(string $ownedKey): TurnTicket
    {
        $slot = $this->slots[$ownedKey] ?? null;
        if ($slot instanceof Active) {
            return $this->enterDeactivationTurn($ownedKey, $slot);
        }

        if ($slot === null || $slot instanceof Evicting) {
            throw IllegalStateTransition::of($this, $this->slotName($slot), 'beginDeactivateInstance');
        }

        throw new ActorBusy($slot->reference);
    }

    private function beginDeactivateUnheldInstance(
        Actor $actor,
        ActorReference $fallbackReference,
    ): EvictTicket|UnheldLiveCollision {
        if ($this->unheldDeactivating->offsetExists($actor)) {
            throw new ActorBusy($this->unheldDeactivating[$actor]['reference']);
        }

        $fallbackKey = self::keyOf($fallbackReference);
        $slot = $this->slots[$fallbackKey] ?? null;
        if ($slot === null) {
            $gen = $this->nextGen++;
            $this->reserveUnheldStep($actor, $fallbackReference, $gen);
            $this->slots[$fallbackKey] = new Evicting(gen: $gen, reference: $fallbackReference, actor: $actor);

            return new EvictTicket(key: $fallbackKey, gen: $gen, reference: $fallbackReference);
        }

        if ($slot instanceof Evicting) {
            throw new ActorBusy($fallbackReference);
        }

        $deferredToActivation = $slot instanceof Activating;
        if ($deferredToActivation) {
            $this->slots[$fallbackKey] = new Activating(
                gen: $slot->gen,
                reference: $slot->reference,
                clearFirst: $slot->clearFirst,
                actor: $slot->actor,
                preActivationCleared: $slot->preActivationCleared,
                statesResolved: $slot->statesResolved,
                deferredClear: true,
            );
        }

        $stepId = $this->nextGen++;
        $this->reserveUnheldStep($actor, $fallbackReference, $stepId);

        return new UnheldLiveCollision(
            actor: $actor,
            reference: $fallbackReference,
            deferredToActivation: $deferredToActivation,
            stepId: $stepId,
        );
    }

    /**
     * Completes eviction of an unheld instance on a vacant key.
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function finishEvict(EvictTicket $ticket, bool $ok): void
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Evicting || $slot->gen !== $ticket->gen) {
            throw IllegalStateTransition::of($this, $this->slotName($slot), 'finishEvict');
        }

        $this->releaseUnheldStep($slot->actor, $ticket->gen);
        unset($this->slots[$ticket->key]);
        $this->updateDirty($ticket->key, $ok);
    }

    /**
     * Completes the `onDeactivation()` hook reservation for an unheld instance colliding with a live slot.
     *
     * @throws IllegalStateTransition When the collision reservation was already closed
     */
    public function finishUnheldCollision(UnheldLiveCollision $collision): void
    {
        if (!$this->hasOpenUnheldStep($collision->actor, $collision->stepId)) {
            throw IllegalStateTransition::of($this, 'UnheldCollision', 'finishUnheldCollision');
        }

        $this->releaseUnheldStep($collision->actor, $collision->stepId);
    }

    /**
     * Idempotent non-suspending Fiber-unwind transition for an `ActivationTicket`.
     */
    public function unwindActivation(ActivationTicket $ticket): void
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Activating || $slot->gen !== $ticket->gen) {
            return;
        }

        if ($slot->actor !== null) {
            unset($this->byInstance[$slot->actor]);
        }
        unset($this->slots[$ticket->key]);

        if ($slot->clearFirst || $slot->statesResolved || $slot->deferredClear || $slot->actor !== null) {
            $this->dirty[$ticket->key] = true;
        }
    }

    /**
     * Idempotent non-suspending Fiber-unwind transition for a `TurnTicket`.
     */
    public function unwindTurn(TurnTicket $ticket): void
    {
        $slot = $this->matchingOpenTurnSlot($ticket);
        if ($slot === null) {
            return;
        }

        $openTurns = $slot->openTurns;
        unset($openTurns[$ticket->turnId]);
        $remaining = $slot->turns - 1;
        $this->dirty[$ticket->key] = true;

        if ($slot instanceof Active && $remaining === 0) {
            unset($this->byInstance[$slot->actor], $this->slots[$ticket->key]);

            return;
        }

        $this->slots[$ticket->key] = $slot instanceof Active
            ? new Active(
                gen: $slot->gen,
                reference: $slot->reference,
                actor: $slot->actor,
                states: $slot->states,
                turns: $remaining,
                retention: Retention::Poison,
                hookCalled: $slot->hookCalled,
                openTurns: $openTurns,
            )
            : new RollingBackNested(
                gen: $slot->gen,
                reference: $slot->reference,
                actor: $slot->actor,
                states: $slot->states,
                turns: $remaining,
                retention: Retention::Poison,
                hookCalled: $slot->hookCalled,
                openTurns: $openTurns,
                stepId: $slot->stepId,
            );
    }

    /**
     * Idempotent non-suspending Fiber-unwind transition for a `NestedRollbackTicket`.
     */
    public function unwindNestedRollback(NestedRollbackTicket $ticket): void
    {
        $slot = $this->matchingRollingBack($ticket);
        if ($slot === null) {
            return;
        }

        $this->dirty[$ticket->key] = true;
        if ($slot->turns > 0) {
            $this->slots[$ticket->key] = new Active(
                gen: $slot->gen,
                reference: $slot->reference,
                actor: $slot->actor,
                states: $slot->states,
                turns: $slot->turns,
                retention: Retention::Poison,
                hookCalled: $slot->hookCalled,
                openTurns: $slot->openTurns,
            );

            return;
        }

        unset($this->byInstance[$slot->actor], $this->slots[$ticket->key]);
    }

    /**
     * Idempotent non-suspending Fiber-unwind transition for a `SettleTicket`.
     */
    public function unwindSettle(SettleTicket $ticket): void
    {
        $slot = $this->matchingSettling($ticket);
        if ($slot === null) {
            return;
        }

        unset($this->byInstance[$slot->actor], $this->slots[$ticket->key]);
        $this->dirty[$ticket->key] = true;
    }

    /**
     * Idempotent non-suspending Fiber-unwind transition for a `ClearTicket`.
     */
    public function unwindClear(ClearTicket $ticket): void
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Clearing || $slot->gen !== $ticket->gen) {
            return;
        }

        if ($slot->actor !== null) {
            unset($this->byInstance[$slot->actor]);
        }
        unset($this->slots[$ticket->key]);
        $this->dirty[$ticket->key] = true;
    }

    /**
     * Idempotent non-suspending Fiber-unwind transition for an `EvictTicket`.
     */
    public function unwindEvict(EvictTicket $ticket): void
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Evicting || $slot->gen !== $ticket->gen) {
            return;
        }

        $this->releaseUnheldStep($slot->actor, $ticket->gen);
        unset($this->slots[$ticket->key]);
        $this->dirty[$ticket->key] = true;
    }

    /**
     * Idempotent non-suspending Fiber-unwind transition for an `UnheldLiveCollision` hook reservation.
     */
    public function unwindUnheldCollision(UnheldLiveCollision $collision): void
    {
        $this->releaseUnheldStep($collision->actor, $collision->stepId);
    }

    /** Read-only snapshot of a key's current slot, or `null` when vacant. */
    public function slot(string $key): Activating|Active|RollingBackNested|Settling|Clearing|Evicting|null
    {
        return $this->slots[$key] ?? null;
    }

    /** Read-only lookup of the canonical key currently holding `$actor`, or `null`. */
    public function ownerKeyOf(Actor $actor): ?string
    {
        return $this->byInstance[$actor] ?? null;
    }

    /** Read-only lookup of the reference under which `$actor` is currently running an unheld deactivation, or `null`. */
    public function unheldReferenceOf(Actor $actor): ?ActorReference
    {
        return ($this->unheldDeactivating[$actor] ?? null)['reference'] ?? null;
    }

    /** Whether `$key` is currently marked dirty for pre-activation cache clearing. */
    public function isDirty(string $key): bool
    {
        return array_key_exists($key, $this->dirty);
    }

    /** Number of currently held actor instances in `$byInstance`. */
    public function heldInstanceCount(): int
    {
        return count($this->byInstance);
    }

    /** Number of actor instances currently reserved in `$unheldDeactivating`. */
    public function unheldDeactivatingCount(): int
    {
        return count($this->unheldDeactivating);
    }

    private function reserveUnheldStep(Actor $actor, ActorReference $reference, int $stepId): void
    {
        $this->unheldDeactivating[$actor] = ['reference' => $reference, 'stepId' => $stepId];
    }

    private function hasOpenUnheldStep(Actor $actor, int $stepId): bool
    {
        return (
            $this->unheldDeactivating->offsetExists($actor)
            && $this->unheldDeactivating[$actor]['stepId'] === $stepId
        );
    }

    private function releaseUnheldStep(Actor $actor, int $stepId): void
    {
        if (!$this->hasOpenUnheldStep($actor, $stepId)) {
            return;
        }

        unset($this->unheldDeactivating[$actor]);
    }

    /** Number of currently non-vacant slots. */
    public function slotCount(): int
    {
        return count($this->slots);
    }

    private function startActivation(string $key, ActorReference $reference): ActivationTicket
    {
        $gen = $this->nextGen++;
        $clearFirst = array_key_exists($key, $this->dirty);
        $this->slots[$key] = new Activating(gen: $gen, reference: $reference, clearFirst: $clearFirst);

        return new ActivationTicket(key: $key, gen: $gen, reference: $reference, clearFirst: $clearFirst);
    }

    private function enterRegularTurn(string $key, Active $slot): TurnTicket
    {
        $turnId = $this->nextTurnId++;
        $openTurns = $slot->openTurns;
        $openTurns[$turnId] = true;

        $this->slots[$key] = new Active(
            gen: $slot->gen,
            reference: $slot->reference,
            actor: $slot->actor,
            states: $slot->states,
            turns: $slot->turns + 1,
            retention: $slot->retention,
            hookCalled: $slot->hookCalled,
            openTurns: $openTurns,
        );

        return new TurnTicket(
            key: $key,
            gen: $slot->gen,
            turnId: $turnId,
            reference: $slot->reference,
            actor: $slot->actor,
            isDeactivationTurn: false,
        );
    }

    private function enterDeactivationTurn(string $key, Active $slot): TurnTicket
    {
        $turnId = $this->nextTurnId++;
        $openTurns = $slot->openTurns;
        $openTurns[$turnId] = true;

        $this->slots[$key] = new Active(
            gen: $slot->gen,
            reference: $slot->reference,
            actor: $slot->actor,
            states: $slot->states,
            turns: $slot->turns + 1,
            retention: $slot->retention->raise(Retention::Clear),
            hookCalled: $slot->hookCalled,
            openTurns: $openTurns,
        );

        return new TurnTicket(
            key: $key,
            gen: $slot->gen,
            turnId: $turnId,
            reference: $slot->reference,
            actor: $slot->actor,
            isDeactivationTurn: true,
        );
    }

    /**
     * @param array<int, true> $openTurns
     */
    private function leaveNestedTurn(
        string $key,
        Active $slot,
        TurnExit $exit,
        int $remaining,
        array $openTurns,
    ): SharedTurn|PoisonedTurn|NestedRollbackTicket {
        if ($exit === TurnExit::Threw) {
            $stepId = $this->nextStepId++;
            $this->slots[$key] = new RollingBackNested(
                gen: $slot->gen,
                reference: $slot->reference,
                actor: $slot->actor,
                states: $slot->states,
                turns: $remaining,
                retention: $slot->retention->raise(Retention::Drop),
                hookCalled: $slot->hookCalled,
                openTurns: $openTurns,
                stepId: $stepId,
            );

            return new NestedRollbackTicket(key: $key, gen: $slot->gen, states: $slot->states, stepId: $stepId);
        }

        $this->slots[$key] = new Active(
            gen: $slot->gen,
            reference: $slot->reference,
            actor: $slot->actor,
            states: $slot->states,
            turns: $remaining,
            retention: $slot->retention,
            hookCalled: $slot->hookCalled,
            openTurns: $openTurns,
        );

        if ($slot->retention === Retention::Poison) {
            $this->dirty[$key] = true;

            return new PoisonedTurn();
        }

        return new SharedTurn();
    }

    private function leaveOutermostTurn(string $key, Active $slot, TurnExit $exit): SettleTicket
    {
        if ($exit === TurnExit::Returned && $slot->retention !== Retention::Poison) {
            return $this->transitionToSettling(
                $key,
                $slot->gen,
                $slot->reference,
                $slot->actor,
                $slot->states,
                SettleOp::Commit,
                $slot->retention,
            );
        }

        return $this->transitionToSettling(
            $key,
            $slot->gen,
            $slot->reference,
            $slot->actor,
            $slot->states,
            SettleOp::RollBack,
            $slot->retention->raise(Retention::Drop),
        );
    }

    // @mago-expect lint:no-boolean-flag-parameter — propagates finishSettle outcome flags
    private function finishCommitSettle(string $key, Settling $slot, bool $ok, bool $cacheClean): ?ClearTicket
    {
        if (!$ok || !$cacheClean) {
            $this->dirty[$key] = true;
        }

        if ($slot->retention === Retention::Clear) {
            return $this->transitionToClearing($key, $slot->gen, $slot->reference, $slot->actor);
        }

        if ($ok && $slot->retention === Retention::Keep) {
            $this->slots[$key] = new Active(
                gen: $slot->gen,
                reference: $slot->reference,
                actor: $slot->actor,
                states: $slot->states,
                turns: 0,
                retention: Retention::Keep,
                hookCalled: false,
                openTurns: [],
            );

            return null;
        }

        unset($this->byInstance[$slot->actor], $this->slots[$key]);

        return null;
    }

    // @mago-expect lint:no-boolean-flag-parameter — propagates finishSettle outcome flag
    private function finishRollBackSettle(string $key, Settling $slot, bool $ok): ?ClearTicket
    {
        if (!$ok) {
            $this->dirty[$key] = true;
        }

        if (!$ok || $slot->retention === Retention::Clear || $slot->retention === Retention::Poison) {
            return $this->transitionToClearing($key, $slot->gen, $slot->reference, $slot->actor);
        }

        unset($this->byInstance[$slot->actor], $this->slots[$key]);

        return null;
    }

    /**
     * @param array<string, ActorState> $states
     */
    // @mago-expect lint:excessive-parameter-list — internal helper constructing Settling slot and matching SettleTicket
    private function transitionToSettling(
        string $key,
        int $gen,
        ActorReference $reference,
        Actor $actor,
        array $states,
        SettleOp $op,
        Retention $retention,
    ): SettleTicket {
        $stepId = $this->nextStepId++;
        $this->slots[$key] = new Settling(
            gen: $gen,
            reference: $reference,
            actor: $actor,
            states: $states,
            op: $op,
            retention: $retention,
            stepId: $stepId,
        );

        return new SettleTicket(key: $key, gen: $gen, op: $op, states: $states, stepId: $stepId);
    }

    private function transitionToClearing(string $key, int $gen, ActorReference $reference, ?Actor $actor): ClearTicket
    {
        $this->slots[$key] = new Clearing(gen: $gen, reference: $reference, actor: $actor);

        return new ClearTicket(key: $key, gen: $gen, reference: $reference);
    }

    // @mago-expect lint:no-boolean-flag-parameter — internal helper vacating a failed activation and updating dirty state
    private function vacateFailedActivation(string $key, Activating $slot, bool $markDirty): void
    {
        if ($slot->actor !== null) {
            unset($this->byInstance[$slot->actor]);
        }
        unset($this->slots[$key]);
        if ($markDirty) {
            $this->dirty[$key] = true;
        }
    }

    // @mago-expect lint:no-boolean-flag-parameter — clears or sets dirty flag from finishClear/finishEvict outcome
    private function updateDirty(string $key, bool $ok): void
    {
        if ($ok) {
            unset($this->dirty[$key]);

            return;
        }

        $this->dirty[$key] = true;
    }

    private function requireActivating(ActivationTicket $ticket, string $trigger): Activating
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Activating || $slot->gen !== $ticket->gen) {
            throw IllegalStateTransition::of($this, $this->slotName($slot), $trigger);
        }

        return $slot;
    }

    private function requireOpenTurnSlot(TurnTicket $ticket, string $trigger): Active|RollingBackNested
    {
        $slot = $this->matchingOpenTurnSlot($ticket);
        if ($slot === null) {
            throw IllegalStateTransition::of($this, $this->slotName($this->slots[$ticket->key] ?? null), $trigger);
        }

        return $slot;
    }

    private function matchingOpenTurnSlot(TurnTicket $ticket): Active|RollingBackNested|null
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Active && !$slot instanceof RollingBackNested) {
            return null;
        }

        if ($slot->gen !== $ticket->gen || $slot->turns < 1 || !array_key_exists($ticket->turnId, $slot->openTurns)) {
            return null;
        }

        return $slot;
    }

    private function matchingRollingBack(NestedRollbackTicket $ticket): ?RollingBackNested
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof RollingBackNested || $slot->gen !== $ticket->gen || $slot->stepId !== $ticket->stepId) {
            return null;
        }

        return $slot;
    }

    private function matchingSettling(SettleTicket $ticket): ?Settling
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Settling || $slot->gen !== $ticket->gen || $slot->stepId !== $ticket->stepId) {
            return null;
        }

        return $slot;
    }

    private function slotName(Activating|Active|RollingBackNested|Settling|Clearing|Evicting|null $slot): string
    {
        return $slot === null ? 'Vacant' : $slot::class;
    }
}
