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
 * Transitions, including Fiber unwind, must remain synchronous and free of I/O, reflection and logging.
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

    /**
     * @param Retention $afterTurn what happens to an activation after its outermost turn commits: `Keep` retains it for
     *                             the next turn; `Drop` removes it
     */
    public function __construct(
        private readonly Retention $afterTurn = Retention::Keep,
    ) {
        $this->byInstance = new WeakMap();
        $this->unheldDeactivating = new WeakMap();
    }

    /**
     * @throws JsonException When the actor type or id is not valid UTF-8
     */
    public static function keyOf(ActorReference $reference): string
    {
        return json_encode([$reference->getActorType(), $reference->getActorId()], JSON_THROW_ON_ERROR);
    }

    /**
     * A call from the sidecar nests into a running turn only if both belong to the same call chain. Usually the sidecar
     * holds other calls back, but not after it has given up on the running one, for example because its caller
     * disconnected.
     *
     * @param ?string $chain reentrancy token of a call from the sidecar, empty without one; null for a turn that may nest
     *                       in any case
     *
     * @throws JsonException When `$reference` cannot be encoded as a canonical key
     * @throws ActorBusy When the key is in an exclusive phase, or runs a turn of another call chain
     */
    public function admitTurn(ActorReference $reference, ?string $chain = null): ActivationTicket|TurnTicket
    {
        $key = self::keyOf($reference);
        $slot = $this->slots[$key] ?? null;

        if ($slot === null) {
            return $this->startActivation($key, $reference, $chain);
        }

        $isIdle = $slot instanceof Active && $slot->turns === 0;
        if ($slot instanceof Active && ($isIdle || $chain === null || $chain !== '' && $chain === $slot->chain)) {
            return $this->enterTurn($key, $isIdle ? $slot->withChain($chain) : $slot, Retention::Keep);
        }

        throw new ActorBusy($reference);
    }

    /**
     * @throws IllegalStateTransition When the ticket is stale or pre-activation clearing was not required/already done
     */
    public function markPreActivationCleared(ActivationTicket $ticket): void
    {
        $slot = $this->requireActivating($ticket, 'markPreActivationCleared');
        if (!$slot->clearFirst || $slot->preActivationCleared) {
            throw IllegalStateTransition::of($this, $this->slotName($slot), 'markPreActivationCleared');
        }

        unset($this->dirty[$ticket->key]);
        $this->slots[$ticket->key] = $slot->withPreActivationCleared();
    }

    /**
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
        $this->slots[$ticket->key] = $slot->withActor($actor);

        return null;
    }

    /**
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function markStatesResolved(ActivationTicket $ticket): void
    {
        $slot = $this->requireActivating($ticket, 'markStatesResolved');
        $this->slots[$ticket->key] = $slot->withStatesResolved();
    }

    /**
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
            retention: $this->afterTurn,
            hookCalled: false,
            openTurns: [$turnId => true],
            chain: $slot->chain,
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
            return $this->transitionToClearing($ticket->key, $slot);
        }

        $this->vacateFailedActivation($ticket->key, $slot, markDirty: $slot->statesResolved || $states !== []);

        return null;
    }

    /**
     * @throws IllegalStateTransition When the ticket is stale or already closed
     */
    public function claimDeactivationHook(TurnTicket $ticket): bool
    {
        $slot = $this->requireOpenTurnSlot($ticket, 'claimDeactivationHook');
        if (!$slot instanceof Active || !$slot->retention->atLeast(Retention::Clear) || $slot->hookCalled) {
            return false;
        }

        $this->slots[$ticket->key] = $slot->withHookCalled();

        return true;
    }

    /**
     * @throws IllegalStateTransition When the ticket is stale or already closed
     */
    public function leaveTurn(
        TurnTicket $ticket,
        TurnExit $exit,
    ): SharedTurn|PoisonedTurn|NestedRollbackTicket|SettleTicket {
        $left = $this->requireOpenTurnSlot($ticket, 'leaveTurn')->withoutTurn($ticket->turnId);

        if ($left instanceof RollingBackNested) {
            $this->dirty[$ticket->key] = true;
            $this->slots[$ticket->key] = $left->withRetention($left->retention->raise(Retention::Poison));

            return new PoisonedTurn();
        }

        if ($left->turns > 0) {
            return $this->leaveNestedTurn($ticket->key, $left, $exit);
        }

        return $this->leaveOutermostTurn($ticket->key, $left, $exit);
    }

    /**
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
            $this->slots[$ticket->key] = $slot->resume($retention);

            return null;
        }

        return $this->transitionToSettling(
            $ticket->key,
            $slot,
            SettleOp::RollBack,
            $retention->raise(Retention::Poison),
        );
    }

    /**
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
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function finishClear(ClearTicket $ticket, bool $ok): void
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Clearing || $slot->gen !== $ticket->gen) {
            throw IllegalStateTransition::of($this, $this->slotName($slot), 'finishClear');
        }

        $this->vacate($ticket->key, $slot->actor);
        $this->updateDirty($ticket->key, $ok);
    }

    /**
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
            return $this->enterTurn($ownedKey, $slot, Retention::Clear);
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
            $this->slots[$fallbackKey] = $slot->withDeferredClear();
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
     * @throws IllegalStateTransition When the collision reservation was already closed
     */
    public function finishUnheldCollision(UnheldLiveCollision $collision): void
    {
        if (!$this->hasOpenUnheldStep($collision->actor, $collision->stepId)) {
            throw IllegalStateTransition::of($this, 'UnheldCollision', 'finishUnheldCollision');
        }

        $this->releaseUnheldStep($collision->actor, $collision->stepId);
    }

    public function unwindActivation(ActivationTicket $ticket): void
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Activating || $slot->gen !== $ticket->gen) {
            return;
        }

        $this->vacate($ticket->key, $slot->actor);

        if ($slot->clearFirst || $slot->statesResolved || $slot->deferredClear || $slot->actor !== null) {
            $this->dirty[$ticket->key] = true;
        }
    }

    public function unwindTurn(TurnTicket $ticket): void
    {
        $slot = $this->matchingOpenTurnSlot($ticket);
        if ($slot === null) {
            return;
        }

        $left = $slot->withoutTurn($ticket->turnId);
        $this->dirty[$ticket->key] = true;

        if ($left instanceof Active && $left->turns === 0) {
            $this->vacate($ticket->key, $left->actor);

            return;
        }

        $this->slots[$ticket->key] = $left->withRetention(Retention::Poison);
    }

    public function unwindNestedRollback(NestedRollbackTicket $ticket): void
    {
        $slot = $this->matchingRollingBack($ticket);
        if ($slot === null) {
            return;
        }

        $this->dirty[$ticket->key] = true;
        if ($slot->turns > 0) {
            $this->slots[$ticket->key] = $slot->resume(Retention::Poison);

            return;
        }

        $this->vacate($ticket->key, $slot->actor);
    }

    public function unwindSettle(SettleTicket $ticket): void
    {
        $slot = $this->matchingSettling($ticket);
        if ($slot === null) {
            return;
        }

        $this->vacate($ticket->key, $slot->actor);
        $this->dirty[$ticket->key] = true;
    }

    public function unwindClear(ClearTicket $ticket): void
    {
        $slot = $this->slots[$ticket->key] ?? null;
        if (!$slot instanceof Clearing || $slot->gen !== $ticket->gen) {
            return;
        }

        $this->vacate($ticket->key, $slot->actor);
        $this->dirty[$ticket->key] = true;
    }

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

    public function unwindUnheldCollision(UnheldLiveCollision $collision): void
    {
        $this->releaseUnheldStep($collision->actor, $collision->stepId);
    }

    public function slot(string $key): Activating|Active|RollingBackNested|Settling|Clearing|Evicting|null
    {
        return $this->slots[$key] ?? null;
    }

    public function ownerKeyOf(Actor $actor): ?string
    {
        return $this->byInstance[$actor] ?? null;
    }

    public function unheldReferenceOf(Actor $actor): ?ActorReference
    {
        return ($this->unheldDeactivating[$actor] ?? null)['reference'] ?? null;
    }

    public function isDirty(string $key): bool
    {
        return array_key_exists($key, $this->dirty);
    }

    /**
     * @return list<Actor> actors kept in memory that run no turn
     */
    public function idleActors(): array
    {
        $idle = array_filter(
            $this->slots,
            static fn(object $slot): bool => $slot instanceof Active && $slot->turns === 0,
        );

        /** @var array<string, Active> $idle */
        return array_values(array_map(static fn(Active $slot): Actor => $slot->actor, $idle));
    }

    public function heldInstanceCount(): int
    {
        return count($this->byInstance);
    }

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

    public function slotCount(): int
    {
        return count($this->slots);
    }

    private function startActivation(string $key, ActorReference $reference, ?string $chain): ActivationTicket
    {
        $gen = $this->nextGen++;
        $clearFirst = array_key_exists($key, $this->dirty);
        $this->slots[$key] = new Activating(gen: $gen, reference: $reference, clearFirst: $clearFirst, chain: $chain);

        return new ActivationTicket(key: $key, gen: $gen, reference: $reference, clearFirst: $clearFirst);
    }

    private function enterTurn(string $key, Active $slot, Retention $raiseTo): TurnTicket
    {
        $turnId = $this->nextTurnId++;
        $this->slots[$key] = $slot->withTurnOpened($turnId)->withRetention($slot->retention->raise($raiseTo));

        return new TurnTicket(
            key: $key,
            gen: $slot->gen,
            turnId: $turnId,
            reference: $slot->reference,
            actor: $slot->actor,
            isDeactivationTurn: $raiseTo === Retention::Clear,
        );
    }

    private function leaveNestedTurn(
        string $key,
        Active $left,
        TurnExit $exit,
    ): SharedTurn|PoisonedTurn|NestedRollbackTicket {
        if ($exit === TurnExit::Threw) {
            $stepId = $this->nextStepId++;
            $this->slots[$key] = $left->rollingBack($stepId, $left->retention->raise(Retention::Drop));

            return new NestedRollbackTicket(key: $key, gen: $left->gen, states: $left->states, stepId: $stepId);
        }

        $this->slots[$key] = $left;

        if ($left->retention === Retention::Poison) {
            $this->dirty[$key] = true;

            return new PoisonedTurn();
        }

        return new SharedTurn();
    }

    private function leaveOutermostTurn(string $key, Active $left, TurnExit $exit): SettleTicket
    {
        if ($exit === TurnExit::Returned && $left->retention !== Retention::Poison) {
            return $this->transitionToSettling($key, $left, SettleOp::Commit, $left->retention);
        }

        return $this->transitionToSettling($key, $left, SettleOp::RollBack, $left->retention->raise(Retention::Drop));
    }

    // @mago-expect lint:no-boolean-flag-parameter — propagates finishSettle outcome flags
    private function finishCommitSettle(string $key, Settling $slot, bool $ok, bool $cacheClean): ?ClearTicket
    {
        if (!$ok || !$cacheClean) {
            $this->dirty[$key] = true;
        }

        if ($slot->retention === Retention::Clear) {
            return $this->transitionToClearing($key, $slot);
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

        $this->vacate($key, $slot->actor);

        return null;
    }

    // @mago-expect lint:no-boolean-flag-parameter — propagates finishSettle outcome flag
    private function finishRollBackSettle(string $key, Settling $slot, bool $ok): ?ClearTicket
    {
        if (!$ok) {
            $this->dirty[$key] = true;
        }

        if (!$ok || $slot->retention === Retention::Clear || $slot->retention === Retention::Poison) {
            return $this->transitionToClearing($key, $slot);
        }

        $this->vacate($key, $slot->actor);

        return null;
    }

    private function transitionToSettling(
        string $key,
        Active|RollingBackNested $slot,
        SettleOp $op,
        Retention $retention,
    ): SettleTicket {
        $stepId = $this->nextStepId++;
        $this->slots[$key] = new Settling(
            gen: $slot->gen,
            reference: $slot->reference,
            actor: $slot->actor,
            states: $slot->states,
            op: $op,
            retention: $retention,
            stepId: $stepId,
        );

        return new SettleTicket(key: $key, gen: $slot->gen, op: $op, states: $slot->states, stepId: $stepId);
    }

    private function transitionToClearing(string $key, Activating|Settling $slot): ClearTicket
    {
        $this->slots[$key] = new Clearing(gen: $slot->gen, reference: $slot->reference, actor: $slot->actor);

        return new ClearTicket(key: $key, gen: $slot->gen, reference: $slot->reference);
    }

    private function vacate(string $key, ?Actor $actor): void
    {
        if ($actor !== null) {
            unset($this->byInstance[$actor]);
        }
        unset($this->slots[$key]);
    }

    // @mago-expect lint:no-boolean-flag-parameter — internal helper vacating a failed activation and updating dirty state
    private function vacateFailedActivation(string $key, Activating $slot, bool $markDirty): void
    {
        $this->vacate($key, $slot->actor);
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
