<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Client\Internal\OutgoingCalls;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\Internal\ActorBusy;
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
        return json_encode([$reference->actorType, $reference->id], JSON_THROW_ON_ERROR);
    }

    /**
     * A call from the sidecar nests into a running turn only if both belong to the same call chain. Usually the sidecar
     * holds other calls back, but not after it has given up on the running one, for example because its caller
     * disconnected.
     *
     * @param ?string $chain reentrancy token of a call from the sidecar, empty without one; null for a turn that may nest
     *                       in any case
     * @param ?OutgoingCalls $calls see {@see TurnTicket}
     *
     * @throws JsonException When `$reference` cannot be encoded as a canonical key
     * @throws ActorBusy When the key is in an exclusive phase, or runs a turn of another call chain
     */
    public function admitTurn(
        ActorReference $reference,
        ?string $chain = null,
        ?OutgoingCalls $calls = null,
    ): ActivationTicket|TurnTicket {
        $key = self::keyOf($reference);
        $slot = $this->slots[$key] ?? null;

        if ($slot === null) {
            $ticket = new ActivationTicket($key, $reference, $chain, $calls);
            $this->slots[$key] = new Activating($ticket);

            return $ticket;
        }

        if ($slot instanceof Active && $slot->admits($chain)) {
            return $this->openTurn($key, $slot, $chain, $calls);
        }

        throw new ActorBusy($reference);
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
     * @throws IllegalStateTransition When the ticket is stale, or `$actor` is not bound
     */
    public function succeedActivation(ActivationTicket $ticket, Actor $actor, ActorStates $states): TurnTicket
    {
        $slot = $this->requireSlot($ticket, Activating::class, 'succeedActivation');
        if ($slot->actor() !== $actor) {
            throw $this->illegal($slot, 'succeedActivation');
        }

        return $this->openTurn(
            $ticket->key,
            new Active($ticket->reference, $actor, $states, $this->afterTurn),
            $ticket->chain,
            $ticket->outgoingCalls,
        );
    }

    /**
     * @throws IllegalStateTransition When the ticket is stale or already closed
     */
    public function claimDeactivationHook(TurnTicket $ticket): bool
    {
        $slot = $this->requireSlot($ticket, Slot::class, 'claimDeactivationHook');
        if (!$slot instanceof Active || $slot->hookCalled) {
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
            // Another turn is still committing or rolling back the states that this turn shares.
            $this->unwind($ticket);

            return new PoisonedTurn();
        }

        $left = $slot->withoutTurn($ticket->turnId);

        $isNested = array_key_exists($left->outermostTurn, $left->openTurns);

        return $isNested && !$ticket->failsOpenTurns($exit)
            ? $this->leaveNestedTurn($ticket, $left, $exit)
            : $this->leaveUnenclosedTurn($ticket, $left, $exit);
    }

    /** The outermost turn commits for this one, and learns of its failure as the answer to its own call. */
    private function leaveNestedTurn(
        TurnTicket $turn,
        Active $left,
        TurnExit $exit,
    ): SharedTurn|PoisonedTurn|NestedRollbackTicket {
        if ($exit === TurnExit::Threw) {
            $ticket = new NestedRollbackTicket($turn->key, $left->states, $turn->enclosing);
            $this->slots[$turn->key] = new RollingBackNested($ticket, $left->withRetentionRaisedTo(Retention::Drop));

            return $ticket;
        }

        $this->slots[$turn->key] = $left;

        return $left->retention === Retention::Poison ? new PoisonedTurn() : new SharedTurn();
    }

    /**
     * The outermost turn, one that it left behind, or a failed deactivation. No other turn commits for it or learns of its
     * failure. So it commits before it answers, or takes the open turns down with it. The activation is then forgotten
     * together with its states, and there is nothing to roll back.
     */
    private function leaveUnenclosedTurn(TurnTicket $ticket, Active $left, TurnExit $exit): SettleTicket|PoisonedTurn
    {
        if ($exit === TurnExit::Threw || $left->retention === Retention::Poison) {
            $this->unwind($ticket);

            return new PoisonedTurn();
        }

        $settle = new SettleTicket($ticket->key, $left->states);
        $this->slots[$ticket->key] = new Settling($settle, $left);

        return $settle;
    }

    /**
     * The states are rolled back, so the open turns must learn of it. After a failed rollback, {@see unwind()} poisons the
     * activation instead.
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function finishNestedRollback(NestedRollbackTicket $ticket): void
    {
        $slot = $this->requireSlot($ticket, RollingBackNested::class, 'finishNestedRollback');
        $left = $slot->rolledBack();
        $ticket->enclosing->mustReportFailure($left);
        $this->continueWith($ticket->key, $left);
    }

    /**
     * The states are committed. After a failed commit, {@see unwind()} forgets the activation, or poisons it for the turns
     * that are still open.
     *
     * @throws IllegalStateTransition When the ticket is stale
     */
    public function finishSettle(SettleTicket $ticket): void
    {
        $this->continueWith($ticket->key, $this->requireSlot($ticket, Settling::class, 'finishSettle')->committed());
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
            $retiring = $slot->withRetentionRaisedTo(Retention::Drop);

            return $this->openTurn($holder->key, $retiring, chain: null, calls: null, isDeactivationTurn: true);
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
            : new UnheldLiveCollision($key, $reference, $actor);
        if ($ticket instanceof EvictTicket) {
            $this->slots[$key] = new Evicting($ticket, $actor);
        }
        $this->holders[$actor] = $ticket;

        return $ticket;
    }

    /**
     * Ends an activation that failed or a deactivation without an activation, and gives up any other phase or turn that
     * was not finished, for example because its Fiber was destroyed. Does nothing for a stale ticket, so callers can
     * always unwind in a `finally` block.
     */
    public function unwind(ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|EvictTicket|UnheldLiveCollision $ticket): void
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

        $this->continueWith($ticket->key, $slot->unwound($ticket));
    }

    public function slot(string $key): ?Slot
    {
        return $this->slots[$key] ?? null;
    }

    public function holderOf(Actor $actor): ActivationTicket|EvictTicket|UnheldLiveCollision|null
    {
        return $this->holders[$actor] ?? null;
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
        ?OutgoingCalls $calls,
        bool $isDeactivationTurn = false,
    ): TurnTicket {
        $turnId = $this->nextTurnId++;
        $this->slots[$key] = $active->withTurn($turnId, $chain, $calls);

        return new TurnTicket(
            $key,
            $turnId,
            $active->reference,
            $active->actor(),
            $isDeactivationTurn,
            $calls,
            EnclosingCalls::of($active),
        );
    }

    /** @param ?Slot $next null when the key becomes vacant */
    private function continueWith(string $key, ?Slot $next): void
    {
        if ($next !== null) {
            $this->slots[$key] = $next;

            return;
        }

        $actor = $this->slot($key)?->actor();
        if ($actor !== null) {
            unset($this->holders[$actor]);
        }
        unset($this->slots[$key]);
    }

    private function slotHeldBy(ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|EvictTicket $ticket): ?Slot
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
        ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|EvictTicket $ticket,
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
