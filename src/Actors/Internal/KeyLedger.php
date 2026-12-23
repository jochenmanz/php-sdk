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
 * Decides who may use an actor: which activation holds its key, in which phase it is, and which turns are open.
 *
 * Starting a phase returns a ticket, and only that ticket can finish the phase. A ticket whose phase was left another way
 * is stale: finishing with it throws, unwinding with it does nothing.
 *
 * Transitions, including Fiber unwind, must remain synchronous and free of I/O, reflection and logging.
 *
 * @internal
 */
// @mago-expect lint:too-many-methods — one method per transition
// @mago-expect lint:cyclomatic-complexity — cohesive single-key transition table covering all six slot variants
// @mago-expect lint:kan-defect — single authoritative ownership ledger
final class KeyLedger
{
    /** @var array<string, Slot> */
    private array $slots = [];

    /** @var WeakMap<Actor, ActivationTicket|EvictTicket|UnheldLiveCollision> what each instance is in use for */
    private WeakMap $holders;

    /** @var array<string, true> keys whose cache may be stale */
    private array $dirty = [];

    private int $nextTurnId = 1;

    /**
     * @param Retention $afterTurn what happens to an activation after its outermost turn commits: `Keep` retains it for
     *                             the next turn; `Drop` removes it
     */
    public function __construct(
        private readonly Retention $afterTurn = Retention::Keep,
    ) {
        $this->holders = new WeakMap();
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
            $ticket = new ActivationTicket($key, $reference, clearFirst: $this->isDirty($key), chain: $chain);
            $this->slots[$key] = new Activating($ticket);

            return $ticket;
        }

        if ($slot instanceof Active && $slot->admits($chain)) {
            return $this->openTurn($key, $slot, $chain);
        }

        throw new ActorBusy($reference);
    }

    /**
     * @throws IllegalStateTransition When the ticket is stale or pre-activation clearing was not required/already done
     */
    public function markPreActivationCleared(ActivationTicket $ticket): void
    {
        $slot = $this->requireSlot($ticket, Activating::class, 'markPreActivationCleared');
        if (!$slot->needsClearing()) {
            throw $this->illegal($slot, 'markPreActivationCleared');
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
        $slot = $this->requireSlot($ticket, Activating::class, 'bindInstance');
        if ($slot->actor() !== null) {
            throw $this->illegal($slot, 'bindInstance');
        }

        $holder = $this->holderOf($actor);
        if ($holder !== null) {
            return $holder->key;
        }

        $this->holders[$actor] = $ticket;
        $this->slots[$ticket->key] = $slot->withActor($actor);

        return null;
    }

    /**
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function markStatesResolved(ActivationTicket $ticket): void
    {
        $slot = $this->requireSlot($ticket, Activating::class, 'markStatesResolved');
        $this->slots[$ticket->key] = $slot->withStatesResolved();
    }

    /**
     * @param array<string, ActorState> $states
     *
     * @throws IllegalStateTransition When the ticket is stale, `$actor` is not bound, or required clearing did not run
     */
    public function succeedActivation(ActivationTicket $ticket, Actor $actor, array $states): TurnTicket
    {
        $slot = $this->requireSlot($ticket, Activating::class, 'succeedActivation');
        if ($slot->actor() !== $actor || $slot->needsClearing()) {
            throw $this->illegal($slot, 'succeedActivation');
        }

        unset($this->dirty[$ticket->key]);

        return $this->openTurn(
            $ticket->key,
            new Active($ticket->reference, $actor, $states, $this->afterTurn),
            $ticket->chain,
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
        $slot = $this->requireSlot($ticket, Activating::class, 'failActivation');
        $mayHaveCached = $slot->deferredClear || $states !== [] && $slot->preActivationCleared;
        if ($mayHaveCached && !$slot->needsClearing()) {
            return $this->startClearing($ticket->key, $ticket->reference, $slot->actor());
        }

        if ($slot->needsClearing() || $slot->statesResolved || $states !== []) {
            $this->dirty[$ticket->key] = true;
        }
        $this->vacate($ticket->key);

        return null;
    }

    /**
     * @throws IllegalStateTransition When the ticket is stale or already closed
     */
    public function claimDeactivationHook(TurnTicket $ticket): bool
    {
        $slot = $this->requireSlot($ticket, Slot::class, 'claimDeactivationHook');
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
        $slot = $this->requireSlot($ticket, Slot::class, 'leaveTurn');
        if (!$slot instanceof Active) {
            // A nested turn is still rolling back the states that this turn shares.
            $this->unwind($ticket);

            return new PoisonedTurn();
        }

        $left = $slot->withoutTurn($ticket->turnId);

        return $left->isIdle()
            ? $this->leaveOutermostTurn($ticket->key, $left, $exit)
            : $this->leaveNestedTurn($ticket->key, $left, $exit);
    }

    private function leaveNestedTurn(
        string $key,
        Active $left,
        TurnExit $exit,
    ): SharedTurn|PoisonedTurn|NestedRollbackTicket {
        if ($exit === TurnExit::Threw) {
            $ticket = new NestedRollbackTicket($key, $left->states);
            $this->slots[$key] = new RollingBackNested($ticket, $left->withRetentionRaisedTo(Retention::Drop));

            return $ticket;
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
        return $exit === TurnExit::Returned && $left->retention !== Retention::Poison
            ? $this->startSettling($key, $left, SettleOp::Commit)
            : $this->startSettling($key, $left->withRetentionRaisedTo(Retention::Drop), SettleOp::RollBack);
    }

    /**
     * @throws IllegalStateTransition When the ticket is stale
     */
    // @mago-expect lint:no-boolean-flag-parameter — outcome of the finished phase
    public function finishNestedRollback(NestedRollbackTicket $ticket, bool $ok): ?SettleTicket
    {
        $active = $this->requireSlot($ticket, RollingBackNested::class, 'finishNestedRollback')->active;
        if (!$ok) {
            $this->dirty[$ticket->key] = true;
            $active = $active->withRetentionRaisedTo(Retention::Poison);
        }

        if ($active->isIdle()) {
            // Every enclosing turn left during the rollback, so nobody else is there to settle.
            $poisoned = $active->withRetentionRaisedTo(Retention::Poison);

            return $this->startSettling($ticket->key, $poisoned, SettleOp::RollBack);
        }

        $this->slots[$ticket->key] = $active;

        return null;
    }

    /**
     * @return ?ClearTicket when the cache must be cleared before the key is vacant
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    // @mago-expect lint:no-boolean-flag-parameter — outcome of the finished phase
    public function finishSettle(SettleTicket $ticket, bool $ok, bool $cacheClean = true): ?ClearTicket
    {
        $active = $this->requireSlot($ticket, Settling::class, 'finishSettle')->active;
        if (!$ok || !$cacheClean) {
            $this->dirty[$ticket->key] = true;
        }

        $rollbackFailed = !$ok && $ticket->op === SettleOp::RollBack;
        if ($rollbackFailed || $active->retention->atLeast(Retention::Clear)) {
            return $this->startClearing($ticket->key, $active->reference, $active->actor());
        }

        if ($ok && $active->retention === Retention::Keep) {
            $this->slots[$ticket->key] = $active;

            return null;
        }

        $this->vacate($ticket->key);

        return null;
    }

    /**
     * Ends the phases that clear the cache: `Clearing` and `Evicting`.
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    // @mago-expect lint:no-boolean-flag-parameter — outcome of the finished phase
    public function finishClear(ClearTicket|EvictTicket $ticket, bool $ok): void
    {
        $this->requireSlot($ticket, Slot::class, 'finishClear');
        $this->vacate($ticket->key);
        if ($ok) {
            unset($this->dirty[$ticket->key]);

            return;
        }

        $this->dirty[$ticket->key] = true;
    }

    /**
     * @throws JsonException When `$fallbackReference` cannot be encoded as a canonical key
     * @throws ActorBusy When the instance's activation, or the eviction of the key of `$fallbackReference`, is in an
     *                   exclusive phase, or when the instance is being deactivated without an activation already
     */
    public function beginDeactivateInstance(
        Actor $actor,
        ActorReference $fallbackReference,
    ): TurnTicket|EvictTicket|UnheldLiveCollision {
        $holder = $this->holderOf($actor);
        if ($holder === null) {
            return $this->beginDeactivateUnheldInstance($actor, $fallbackReference);
        }

        $slot = $this->slots[$holder->key] ?? null;
        if ($holder instanceof ActivationTicket && $slot instanceof Active) {
            $retiring = $slot->withRetentionRaisedTo(Retention::Clear);

            return $this->openTurn($holder->key, $retiring, chain: null, isDeactivationTurn: true);
        }

        throw new ActorBusy($holder->reference);
    }

    private function beginDeactivateUnheldInstance(
        Actor $actor,
        ActorReference $reference,
    ): EvictTicket|UnheldLiveCollision {
        $key = self::keyOf($reference);
        $slot = $this->slots[$key] ?? null;
        if ($slot instanceof Evicting) {
            throw new ActorBusy($reference);
        }

        $ticket = $slot === null
            ? new EvictTicket($key, $reference)
            : new UnheldLiveCollision($key, $reference, $actor, deferredToActivation: $slot instanceof Activating);
        if ($ticket instanceof EvictTicket) {
            $this->slots[$key] = new Evicting($ticket, $actor);
        }
        if ($slot instanceof Activating) {
            $this->slots[$key] = $slot->withDeferredClear();
        }
        $this->holders[$actor] = $ticket;

        return $ticket;
    }

    /**
     * @throws IllegalStateTransition When the collision reservation was already closed
     */
    public function finishUnheldCollision(UnheldLiveCollision $collision): void
    {
        if ($this->holderOf($collision->actor) !== $collision) {
            throw IllegalStateTransition::of($this, 'UnheldCollision', 'finishUnheldCollision');
        }

        unset($this->holders[$collision->actor]);
    }

    /**
     * Gives up a phase or turn that was not finished, for example because its Fiber was destroyed. Does nothing for a
     * stale ticket, so callers can always unwind in a `finally` block.
     */
    public function unwind(ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|ClearTicket|EvictTicket|UnheldLiveCollision $ticket): void
    {
        if ($ticket instanceof UnheldLiveCollision) {
            if ($this->holderOf($ticket->actor) === $ticket) {
                unset($this->holders[$ticket->actor]);
            }

            return;
        }

        $slot = $this->slotHeldBy($ticket);
        if ($slot === null) {
            return;
        }

        if (!$slot instanceof Activating || $slot->mayLeaveStaleCache()) {
            $this->dirty[$ticket->key] = true;
        }

        $remaining = $slot->unwound($ticket);
        if ($remaining === null) {
            $this->vacate($ticket->key);

            return;
        }

        $this->slots[$ticket->key] = $remaining;
    }

    public function slot(string $key): ?Slot
    {
        return $this->slots[$key] ?? null;
    }

    public function holderOf(Actor $actor): ActivationTicket|EvictTicket|UnheldLiveCollision|null
    {
        return $this->holders[$actor] ?? null;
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
        $idle = [];
        foreach ($this->slots as $slot) {
            if (!$slot instanceof Active || !$slot->isIdle()) {
                continue;
            }
            $idle[] = $slot->actor();
        }

        return $idle;
    }

    private function openTurn(
        string $key,
        Active $active,
        ?string $chain,
        bool $isDeactivationTurn = false,
        bool $warnDeferredCollision = false,
    ): TurnTicket {
        $turnId = $this->nextTurnId++;
        $this->slots[$key] = $active->withTurn($turnId, $chain);

        return new TurnTicket(
            $key,
            $turnId,
            $active->reference,
            $active->actor(),
            $isDeactivationTurn,
            $warnDeferredCollision,
        );
    }

    private function startSettling(string $key, Active $active, SettleOp $op): SettleTicket
    {
        $ticket = new SettleTicket($key, $op, $active->states);
        $this->slots[$key] = new Settling($ticket, $active);

        return $ticket;
    }

    private function startClearing(string $key, ActorReference $reference, ?Actor $actor): ClearTicket
    {
        $ticket = new ClearTicket($key, $reference);
        $this->slots[$key] = new Clearing($ticket, $actor);

        return $ticket;
    }

    private function vacate(string $key): void
    {
        $actor = $this->slot($key)?->actor();
        if ($actor !== null) {
            unset($this->holders[$actor]);
        }
        unset($this->slots[$key]);
    }

    private function slotHeldBy(ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|ClearTicket|EvictTicket $ticket): ?Slot
    {
        $slot = $this->slot($ticket->key);

        return $slot?->isHeldBy($ticket) ? $slot : null;
    }

    /**
     * @template S of Slot
     *
     * @param class-string<S> $expected
     *
     * @return S
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    private function requireSlot(
        ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|ClearTicket|EvictTicket $ticket,
        string $expected,
        string $trigger,
    ): Slot {
        $slot = $this->slotHeldBy($ticket);

        return $slot instanceof $expected ? $slot : throw $this->illegal($this->slot($ticket->key), $trigger);
    }

    private function illegal(?Slot $slot, string $trigger): IllegalStateTransition
    {
        return IllegalStateTransition::of($this, $slot === null ? 'Vacant' : $slot::class, $trigger);
    }
}
