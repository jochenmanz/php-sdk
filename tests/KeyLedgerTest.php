<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Internal\Activating;
use Dapr\Actors\Internal\ActivationTicket;
use Dapr\Actors\Internal\Active;
use Dapr\Actors\Internal\CallbackLoan;
use Dapr\Actors\Internal\Clearing;
use Dapr\Actors\Internal\ClearTicket;
use Dapr\Actors\Internal\Evicting;
use Dapr\Actors\Internal\EvictTicket;
use Dapr\Actors\Internal\KeyLedger;
use Dapr\Actors\Internal\NestedRollbackTicket;
use Dapr\Actors\Internal\PoisonedTurn;
use Dapr\Actors\Internal\Retention;
use Dapr\Actors\Internal\RollingBackNested;
use Dapr\Actors\Internal\SettleOp;
use Dapr\Actors\Internal\SettleTicket;
use Dapr\Actors\Internal\Settling;
use Dapr\Actors\Internal\SharedTurn;
use Dapr\Actors\Internal\TurnExit;
use Dapr\Actors\Internal\TurnTicket;
use Dapr\Actors\Internal\UnheldLiveCollision;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Exceptions\IllegalStateTransition;
use PHPUnit\Framework\TestCase;

final class KeyLedgerTestActor extends AbstractActor
{
    public function __construct(
        string $id,
        private readonly string $actorType = 'LedgerActor',
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return $this->actorType;
    }
}

final class KeyLedgerTestState extends ActorState
{
    public ?string $value = null;
}

/**
 * Pure unit and model-based state-exploration tests for {@see KeyLedger}.
 */
final class KeyLedgerTest extends TestCase
{
    public function testConstructorTakesNoDependenciesForPurity(): void
    {
        $ctor = new ReflectionClass(KeyLedger::class)->getConstructor();
        self::assertNotNull($ctor);
        self::assertSame(0, $ctor->getNumberOfParameters());
    }

    public function testKeyOfEncodesCanonicalJsonAndRejectsInvalidUtf8(): void
    {
        $k1 = KeyLedger::keyOf(new ActorReference('1', 'Alpha'));
        $k2 = KeyLedger::keyOf(new ActorReference('1', 'Alpha'));
        $k3 = KeyLedger::keyOf(new ActorReference('c', 'a/b'));
        $k4 = KeyLedger::keyOf(new ActorReference('b/c', 'a'));

        self::assertSame('["Alpha","1"]', $k1);
        self::assertSame($k1, $k2);
        self::assertNotSame($k3, $k4);

        $this->expectException(JsonException::class);
        KeyLedger::keyOf(new ActorReference("\xFF", 'Alpha'));
    }

    public function testRetentionLatticeOrderingAndRaiseProperties(): void
    {
        $all = [Retention::Keep, Retention::Drop, Retention::Clear, Retention::Poison];

        self::assertSame(0, Retention::Keep->value);
        self::assertSame(1, Retention::Drop->value);
        self::assertSame(2, Retention::Clear->value);
        self::assertSame(3, Retention::Poison->value);

        foreach ($all as $a) {
            foreach ($all as $b) {
                $expectedValue = max($a->value, $b->value);
                self::assertSame($expectedValue, $a->raise($b)->value);
                self::assertSame($a->raise($b), $b->raise($a), 'raise is commutative');
                self::assertSame($a->value >= $b->value, $a->atLeast($b));
            }
            self::assertSame($a, $a->raise($a), 'raise is idempotent');
        }
    }

    public function testActivationTurnCommitIdleAndReuseSameGeneration(): void
    {
        $ledger = new KeyLedger();
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $actor = new KeyLedgerTestActor('1');
        $states = $this->dummyStates();

        $act = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act);
        self::assertSame($key, $act->key);
        self::assertSame(1, $act->gen);
        self::assertFalse($act->clearFirst);
        self::assertInstanceOf(Activating::class, $ledger->slot($key));
        self::assertNull($ledger->ownerKeyOf($actor));

        self::assertNull($ledger->bindInstance($act, $actor));
        self::assertSame($key, $ledger->ownerKeyOf($actor));
        self::assertSame(1, $ledger->heldInstanceCount());

        $ledger->markStatesResolved($act);
        $activating = $ledger->slot($key);
        self::assertInstanceOf(Activating::class, $activating);
        self::assertTrue($activating->statesResolved);
        self::assertSame($actor, $activating->actor);

        $turn1 = $ledger->succeedActivation($act, $actor, $states);
        self::assertSame(1, $turn1->gen);
        self::assertSame(1, $turn1->turnId);
        self::assertFalse($turn1->isDeactivationTurn);
        self::assertFalse($turn1->warnDeferredCollision);
        self::assertSame($actor, $turn1->actor);
        self::assertFalse($ledger->claimDeactivationHook($turn1));

        $active = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $active);
        self::assertSame(1, $active->turns);
        self::assertSame(Retention::Keep, $active->retention);
        self::assertFalse($active->hookCalled);

        $settle = $ledger->leaveTurn($turn1, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertSame(SettleOp::Commit, $settle->op);
        $settling = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling);
        self::assertSame(Retention::Keep, $settling->retention);

        self::assertNull($ledger->finishSettle($settle, true));
        $idle = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $idle);
        self::assertSame(0, $idle->turns);
        self::assertSame(Retention::Keep, $idle->retention);
        self::assertFalse($idle->hookCalled);
        self::assertSame($key, $ledger->ownerKeyOf($actor));

        $turn2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn2);
        self::assertSame(1, $turn2->gen);
        self::assertSame(2, $turn2->turnId);
        self::assertFalse($turn2->isDeactivationTurn);
        self::assertSame(1, $ledger->slotCount());
    }

    public function testExclusivePhasesRefuseConcurrentAdmissionAndDeactivationWithActorBusy(): void
    {
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $states = $this->dummyStates();

        // 1. Activating (unbound & bound)
        $ledger = new KeyLedger();
        $act = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act);
        $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);

        $actor = new KeyLedgerTestActor('1');
        self::assertNull($ledger->bindInstance($act, $actor));
        $this->assertBusy(
            static fn() => $ledger->beginDeactivateInstance($actor, new ActorReference('other', 'Other')),
            $ref,
        );

        // 2. RollingBackNested
        $turn1 = $ledger->succeedActivation($act, $actor, $states);
        $turn2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn2);
        $rb = $ledger->leaveTurn($turn2, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb);
        self::assertInstanceOf(RollingBackNested::class, $ledger->slot($key));
        $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
        $this->assertBusy(static fn() => $ledger->beginDeactivateInstance($actor, $ref), $ref);

        // 3. Settling
        self::assertNull($ledger->finishNestedRollback($rb, true));
        $deactTurn = $ledger->beginDeactivateInstance($actor, $ref);
        self::assertInstanceOf(TurnTicket::class, $deactTurn);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deactTurn, TurnExit::Returned));
        $settle = $ledger->leaveTurn($turn1, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertInstanceOf(Settling::class, $ledger->slot($key));
        $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
        $this->assertBusy(static fn() => $ledger->beginDeactivateInstance($actor, $ref), $ref);

        // 4. Clearing
        $clear = $ledger->finishSettle($settle, true);
        self::assertInstanceOf(ClearTicket::class, $clear);
        self::assertInstanceOf(Clearing::class, $ledger->slot($key));
        $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
        $this->assertBusy(static fn() => $ledger->beginDeactivateInstance($actor, $ref), $ref);
        $ledger->finishClear($clear, true);
        self::assertNull($ledger->slot($key));

        // 5. Evicting
        $evict = $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref);
        self::assertInstanceOf(EvictTicket::class, $evict);
        self::assertInstanceOf(Evicting::class, $ledger->slot($key));
        $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
        $this->assertBusy(static fn() => $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref), $ref);
        $ledger->finishEvict($evict, true);
        self::assertNull($ledger->slot($key));
    }

    public function testBindInstanceRejectsDuplicateAcrossLiveSlotsAndAllowsSequentialReuse(): void
    {
        $ledger = new KeyLedger();
        $refA = new ActorReference('a', 'LedgerActor');
        $refB = new ActorReference('b', 'LedgerActor');
        $keyA = KeyLedger::keyOf($refA);
        $keyB = KeyLedger::keyOf($refB);
        $shared = new KeyLedgerTestActor('shared');
        $states = $this->dummyStates();

        $actA = $ledger->admitTurn($refA);
        self::assertInstanceOf(ActivationTicket::class, $actA);
        self::assertNull($ledger->bindInstance($actA, $shared));

        // Duplicate while A is Activating
        $actB = $ledger->admitTurn($refB);
        self::assertInstanceOf(ActivationTicket::class, $actB);
        self::assertSame($keyA, $ledger->bindInstance($actB, $shared));
        self::assertSame($keyA, $ledger->ownerKeyOf($shared));
        self::assertNull($ledger->failActivation($actB));
        self::assertNull($ledger->slot($keyB));
        self::assertSame($keyA, $ledger->ownerKeyOf($shared), 'failing B must not release A');

        // Duplicate while A is Active -> Settling -> Clearing
        $turnA = $ledger->succeedActivation($actA, $shared, $states);
        $deactA = $ledger->beginDeactivateInstance($shared, $refA);
        self::assertInstanceOf(TurnTicket::class, $deactA);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deactA, TurnExit::Returned));
        $settleA = $ledger->leaveTurn($turnA, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settleA);
        $clearA = $ledger->finishSettle($settleA, true);
        self::assertInstanceOf(ClearTicket::class, $clearA);

        $actB2 = $ledger->admitTurn($refB);
        self::assertInstanceOf(ActivationTicket::class, $actB2);
        self::assertSame($keyA, $ledger->bindInstance($actB2, $shared), 'Clearing still owns the instance');
        self::assertNull($ledger->failActivation($actB2));

        // After A finishes clearing, sequential reuse by B succeeds
        $ledger->finishClear($clearA, true);
        self::assertNull($ledger->ownerKeyOf($shared));
        self::assertSame(0, $ledger->heldInstanceCount());

        $actB3 = $ledger->admitTurn($refB);
        self::assertInstanceOf(ActivationTicket::class, $actB3);
        self::assertNull($ledger->bindInstance($actB3, $shared));
        self::assertSame($keyB, $ledger->ownerKeyOf($shared));

        // Sequential reuse also works after RollBack + Drop vacation
        $turnB = $ledger->succeedActivation($actB3, $shared, $states);
        $settleB = $ledger->leaveTurn($turnB, TurnExit::Threw);
        self::assertInstanceOf(SettleTicket::class, $settleB);
        self::assertSame(SettleOp::RollBack, $settleB->op);
        $settlingB = $ledger->slot($keyB);
        self::assertInstanceOf(Settling::class, $settlingB);
        self::assertSame(Retention::Drop, $settlingB->retention);
        self::assertNull($ledger->finishSettle($settleB, true));
        self::assertNull($ledger->ownerKeyOf($shared));

        $actA2 = $ledger->admitTurn($refA);
        self::assertInstanceOf(ActivationTicket::class, $actA2);
        self::assertNull($ledger->bindInstance($actA2, $shared));
        self::assertSame($keyA, $ledger->ownerKeyOf($shared));
    }

    public function testNestedRollbackEnclosingExitPoisonsAndDefersSettlementToRollbackOwner(): void
    {
        $ledger = new KeyLedger();
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $actor = new KeyLedgerTestActor('1');
        $states = $this->dummyStates();

        $outer = $this->activate($ledger, $ref, $actor, $states);
        $inner = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $inner);

        // Inner throws -> RollingBackNested with turns=1 (outer still running)
        $rb = $ledger->leaveTurn($inner, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb);
        $slot = $ledger->slot($key);
        self::assertInstanceOf(RollingBackNested::class, $slot);
        self::assertSame(1, $slot->turns);

        // While nested rollback is suspended, claimDeactivationHook returns false
        self::assertFalse($ledger->claimDeactivationHook($outer));

        // Outer exits while nested rollback is still suspended -> PoisonedTurn, turns drops to 0, stays RollingBackNested
        $outerDecision = $ledger->leaveTurn($outer, TurnExit::Returned);
        self::assertInstanceOf(PoisonedTurn::class, $outerDecision);
        self::assertTrue($ledger->isDirty($key));
        $slotAfterOuter = $ledger->slot($key);
        self::assertInstanceOf(RollingBackNested::class, $slotAfterOuter);
        self::assertSame(0, $slotAfterOuter->turns);
        self::assertSame(Retention::Poison, $slotAfterOuter->retention);

        // When nested rollback finishes with turns === 0, it transitions to Settling(RollBack, Poison)
        $settle = $ledger->finishNestedRollback($rb, true);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertSame(SettleOp::RollBack, $settle->op);
        $settling = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling);
        self::assertSame(Retention::Poison, $settling->retention);

        $clear = $ledger->finishSettle($settle, true);
        self::assertInstanceOf(ClearTicket::class, $clear);
        $ledger->finishClear($clear, true);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->ownerKeyOf($actor));
        self::assertFalse($ledger->isDirty($key));
    }

    public function testFailedNestedRollbackPoisonsEnclosingTurns(): void
    {
        $ledger = new KeyLedger();
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $actor = new KeyLedgerTestActor('1');
        $states = $this->dummyStates();

        $outer = $this->activate($ledger, $ref, $actor, $states);
        $mid = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $mid);
        $inner = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $inner);

        $rb = $ledger->leaveTurn($inner, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb);

        // Nested rollback fails -> returns to Active(turns: 2, Poison) and marks dirty
        self::assertNull($ledger->finishNestedRollback($rb, false));
        self::assertTrue($ledger->isDirty($key));
        $active = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $active);
        self::assertSame(Retention::Poison, $active->retention);
        self::assertSame(2, $active->turns);

        // Middle turn returns normally -> gets PoisonedTurn instead of SharedTurn
        self::assertInstanceOf(PoisonedTurn::class, $ledger->leaveTurn($mid, TurnExit::Returned));

        // Outermost turn returns normally -> must RollBack, never Commit
        $settle = $ledger->leaveTurn($outer, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertSame(SettleOp::RollBack, $settle->op);
        $settling = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling);
        self::assertSame(Retention::Poison, $settling->retention);

        $clear = $ledger->finishSettle($settle, true);
        self::assertInstanceOf(ClearTicket::class, $clear);
        $ledger->finishClear($clear, true);
        self::assertNull($ledger->slot($key));
    }

    public function testDeactivationOnVacantIdleAndActiveSlotsRunsHookOnce(): void
    {
        $ledger = new KeyLedger();
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $actor1 = new KeyLedgerTestActor('1');
        $states = $this->dummyStates();

        // 1. Key-addressed deactivation on a vacant key activates via admitTurn, then enters deactivation turn via beginDeactivateInstance
        $act = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act);
        self::assertNull($ledger->bindInstance($act, $actor1));
        $outerTurn = $ledger->succeedActivation($act, $actor1, $states);
        self::assertFalse($outerTurn->isDeactivationTurn);

        $deactTurn = $ledger->beginDeactivateInstance($actor1, $ref);
        self::assertInstanceOf(TurnTicket::class, $deactTurn);
        self::assertTrue($deactTurn->isDeactivationTurn);
        self::assertTrue($ledger->claimDeactivationHook($deactTurn));
        self::assertFalse($ledger->claimDeactivationHook($deactTurn), 'D3: hook claimed at most once per generation');

        // Overlapping deactivation on same generation cannot claim hook a second time
        $nestedDeact = $ledger->beginDeactivateInstance($actor1, $ref);
        self::assertInstanceOf(TurnTicket::class, $nestedDeact);
        self::assertFalse($ledger->claimDeactivationHook($nestedDeact));
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($nestedDeact, TurnExit::Returned));
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deactTurn, TurnExit::Returned));

        $settle = $ledger->leaveTurn($outerTurn, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertSame(SettleOp::Commit, $settle->op);
        $settling = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling);
        self::assertSame(Retention::Clear, $settling->retention);

        $clear = $ledger->finishSettle($settle, true);
        self::assertInstanceOf(ClearTicket::class, $clear);
        $ledger->finishClear($clear, true);
        self::assertNull($ledger->slot($key));

        // 2. Deactivate on idle Active slot
        $actor2 = new KeyLedgerTestActor('1');
        $t = $this->activate($ledger, $ref, $actor2, $states);
        $s = $ledger->leaveTurn($t, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $s);
        self::assertNull($ledger->finishSettle($s, true));

        $idleDeact = $ledger->beginDeactivateInstance($actor2, $ref);
        self::assertInstanceOf(TurnTicket::class, $idleDeact);
        self::assertTrue($idleDeact->isDeactivationTurn);
        self::assertTrue($ledger->claimDeactivationHook($idleDeact));
        $s2 = $ledger->leaveTurn($idleDeact, TurnExit::Threw);
        self::assertInstanceOf(SettleTicket::class, $s2);
        self::assertSame(SettleOp::RollBack, $s2->op);
        $settling2 = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling2);
        self::assertSame(Retention::Clear, $settling2->retention);
        $c2 = $ledger->finishSettle($s2, true);
        self::assertInstanceOf(ClearTicket::class, $c2);
        $ledger->finishClear($c2, true);
        self::assertNull($ledger->slot($key));
    }

    public function testDeactivateInstanceHandlesHeldVacantAndCollisions(): void
    {
        $ledger = new KeyLedger();
        $ref = new ActorReference('007', 'AliasType');
        $key = KeyLedger::keyOf($ref);
        $actor = new KeyLedgerTestActor('7', 'DeclaredType');
        $unheld = new KeyLedgerTestActor('7', 'DeclaredType');
        $states = $this->dummyStates();

        // 1. Held instance uses its owned key, ignoring fallbackReference
        $turn = $this->activate($ledger, $ref, $actor, $states);
        $deact = $ledger->beginDeactivateInstance($actor, new ActorReference('7', 'DeclaredType'));
        self::assertInstanceOf(TurnTicket::class, $deact);
        self::assertSame($key, $deact->key);
        self::assertSame($ref, $deact->reference);
        self::assertTrue($deact->isDeactivationTurn);
        self::assertTrue($ledger->claimDeactivationHook($deact));

        // 2. Unheld instance colliding with Active returns UnheldLiveCollision without disturbing live slot
        $collision = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $collision);
        self::assertSame($unheld, $collision->actor);
        self::assertFalse($collision->deferredToActivation);
        self::assertSame($ref, $ledger->unheldReferenceOf($unheld));
        self::assertSame(1, $ledger->unheldDeactivatingCount());
        $this->assertBusy(
            static fn() => $ledger->beginDeactivateInstance($unheld, $ref),
            $ref,
            'R3: second unheld deactivation of a reserved instance on the same key must be refused with ActorBusy',
        );
        $otherRef = new ActorReference('other', 'AliasType');
        $this->assertBusy(
            static fn() => $ledger->beginDeactivateInstance($unheld, $otherRef),
            $ref,
            'R3: second unheld deactivation of a reserved instance on another key must be refused with ActorBusy',
        );
        $otherAct = $ledger->admitTurn($otherRef);
        self::assertInstanceOf(ActivationTicket::class, $otherAct);
        self::assertSame(
            $key,
            $ledger->bindInstance($otherAct, $unheld),
            'R3: unheld instance reserved during collision hook cannot be bound to another key',
        );
        self::assertNull($ledger->failActivation($otherAct));

        // R3 regression: even if the original live slot vacates while $collision is still open, a second unheld
        // deactivation of $unheld on the now-vacant $ref is refused with ActorBusy (cannot enter Evicting or release
        // $collision prematurely), and bindInstance() on $otherRef still rejects $unheld until finishUnheldCollision().
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deact, TurnExit::Returned));
        $settle = $ledger->leaveTurn($turn, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        $clear = $ledger->finishSettle($settle, true);
        self::assertInstanceOf(ClearTicket::class, $clear);

        // 3. Another unheld instance colliding with Clearing returns UnheldLiveCollision and unwind releases reservation
        $unheld2 = new KeyLedgerTestActor('7', 'DeclaredType');
        $clearCollision = $ledger->beginDeactivateInstance($unheld2, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $clearCollision);
        self::assertFalse($clearCollision->deferredToActivation);
        $ledger->unwindUnheldCollision($clearCollision);
        self::assertNull($ledger->unheldReferenceOf($unheld2));
        $ledger->finishClear($clear, true);
        self::assertNull($ledger->slot($key));

        // Slot $key is now vacant while $unheld's collision hook is still open:
        $this->assertBusy(
            static fn() => $ledger->beginDeactivateInstance($unheld, $ref),
            $ref,
            'R3: vacating the original slot must not allow a second unheld deactivation on the reserved instance',
        );
        $otherActWhileVacant = $ledger->admitTurn($otherRef);
        self::assertInstanceOf(ActivationTicket::class, $otherActWhileVacant);
        self::assertSame($key, $ledger->bindInstance($otherActWhileVacant, $unheld));
        self::assertNull($ledger->failActivation($otherActWhileVacant));

        $ledger->finishUnheldCollision($collision);
        self::assertNull($ledger->unheldReferenceOf($unheld));
        self::assertSame(0, $ledger->unheldDeactivatingCount());
        $this->assertIllegal(static fn() => $ledger->finishUnheldCollision($collision));
        $ledger->unwindUnheldCollision($collision); // idempotent after finish

        // 4. Unheld instance on vacant key enters Evicting, reserves instance against other keys, and clears dirty flag
        $evict1 = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(EvictTicket::class, $evict1);
        self::assertSame($ref, $ledger->unheldReferenceOf($unheld));
        $otherAct2 = $ledger->admitTurn($otherRef);
        self::assertInstanceOf(ActivationTicket::class, $otherAct2);
        self::assertSame(
            $key,
            $ledger->bindInstance($otherAct2, $unheld),
            'R3: unheld instance in Evicting cannot be bound to another key',
        );
        self::assertNull($ledger->failActivation($otherAct2));
        $ledger->finishEvict($evict1, false);
        self::assertNull($ledger->unheldReferenceOf($unheld));
        self::assertTrue($ledger->isDirty($key));

        $evict2 = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(EvictTicket::class, $evict2);
        $ledger->finishEvict($evict2, true);
        self::assertFalse($ledger->isDirty($key));

        // R3 stale-ticket regression: UnheldLiveCollision and EvictTicket allocate reservation IDs from the same
        // sequence so a stale collision ticket can never match and release a newer eviction reservation (or vice versa).
        $staleLedger = new KeyLedger();
        $liveTurn = $this->activate($staleLedger, $ref, $actor, $states);
        $staleCollision1 = $staleLedger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $staleCollision1);
        $staleLedger->finishUnheldCollision($staleCollision1);
        $staleCollision2 = $staleLedger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $staleCollision2);
        $staleLedger->finishUnheldCollision($staleCollision2);

        $liveSettle = $staleLedger->leaveTurn($liveTurn, TurnExit::Threw);
        self::assertInstanceOf(SettleTicket::class, $liveSettle);
        self::assertNull($staleLedger->finishSettle($liveSettle, true));
        self::assertNull($staleLedger->slot($key));

        $activeEvict = $staleLedger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(EvictTicket::class, $activeEvict);
        self::assertNotSame($staleCollision1->stepId, $activeEvict->gen);
        self::assertNotSame($staleCollision2->stepId, $activeEvict->gen);

        $this->assertIllegal(static fn() => $staleLedger->finishUnheldCollision($staleCollision2));
        $staleLedger->unwindUnheldCollision($staleCollision2);
        self::assertSame(
            $ref,
            $staleLedger->unheldReferenceOf($unheld),
            'R3: stale collision ticket must not release an open eviction reservation',
        );
        $otherActDuringEvict = $staleLedger->admitTurn($otherRef);
        self::assertInstanceOf(ActivationTicket::class, $otherActDuringEvict);
        self::assertSame(
            $key,
            $staleLedger->bindInstance($otherActDuringEvict, $unheld),
            'R3: bindInstance must still reject actor while eviction reservation remains open',
        );
        self::assertNull($staleLedger->failActivation($otherActDuringEvict));
        $staleLedger->finishEvict($activeEvict, true);
        self::assertNull($staleLedger->unheldReferenceOf($unheld));

        // 5. Unheld instance colliding with Activating sets deferredClear
        $act = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act);
        $actCollision = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $actCollision);
        self::assertTrue($actCollision->deferredToActivation);
        $ledger->finishUnheldCollision($actCollision);
        $activating = $ledger->slot($key);
        self::assertInstanceOf(Activating::class, $activating);
        self::assertTrue($activating->deferredClear);

        // If activation fails with states -> Clearing
        $clearDeferred = $ledger->failActivation($act, $states);
        self::assertInstanceOf(ClearTicket::class, $clearDeferred);
        $ledger->finishClear($clearDeferred, true);
        self::assertNull($ledger->slot($key));
        self::assertFalse($ledger->isDirty($key));

        // If activation fails without states after deferredClear (on a clean key) -> transitions to Clearing
        $act2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act2);
        $actCollision2 = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $actCollision2);
        self::assertTrue($actCollision2->deferredToActivation);
        $ledger->finishUnheldCollision($actCollision2);
        $clearEmpty = $ledger->failActivation($act2);
        self::assertInstanceOf(ClearTicket::class, $clearEmpty);
        self::assertInstanceOf(Clearing::class, $ledger->slot($key));
        $ledger->finishClear($clearEmpty, false);
        self::assertNull($ledger->slot($key));
        self::assertTrue($ledger->isDirty($key));

        // R4: If dirty key fails BEFORE markPreActivationCleared even after deferredClear collision -> vacates & stays dirty
        $actDirtyCollision = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $actDirtyCollision);
        self::assertTrue($actDirtyCollision->clearFirst);
        $dirtyCollision = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $dirtyCollision);
        self::assertTrue($dirtyCollision->deferredToActivation);
        $ledger->finishUnheldCollision($dirtyCollision);
        self::assertNull(
            $ledger->failActivation($actDirtyCollision),
            'R4: failed pre-activation clear must vacate without issuing a second ClearTicket',
        );
        self::assertNull($ledger->slot($key));
        self::assertTrue($ledger->isDirty($key));

        // If activation succeeds after deferredClear -> keeps cache (Retention::Keep) and flags warnDeferredCollision
        $act3 = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act3);
        self::assertTrue($act3->clearFirst);
        $ledger->markPreActivationCleared($act3);
        self::assertNull($ledger->bindInstance($act3, $actor));
        $actCollision3 = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $actCollision3);
        self::assertTrue($actCollision3->deferredToActivation);
        $ledger->finishUnheldCollision($actCollision3);
        $turn3 = $ledger->succeedActivation($act3, $actor, $states);
        self::assertTrue($turn3->warnDeferredCollision);
        $active3 = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $active3);
        self::assertSame(Retention::Keep, $active3->retention);
        self::assertFalse($ledger->isDirty($key));
        $ledger->unwindTurn($turn3);
    }

    public function testNestedFailureRaisesRetentionToDropAndOuterCommitRespectsT11ThroughT18(): void
    {
        $ledger = new KeyLedger();
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $actor = new KeyLedgerTestActor('1');
        $states = $this->dummyStates();

        // T11 + T12 + T16: nested throw raises retention to Drop; outer survives and commits -> vacates without Clearing
        $outer = $this->activate($ledger, $ref, $actor, $states);
        $inner = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $inner);

        $rb = $ledger->leaveTurn($inner, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb);
        $rbSlot = $ledger->slot($key);
        self::assertInstanceOf(RollingBackNested::class, $rbSlot);
        self::assertSame(Retention::Drop, $rbSlot->retention);

        self::assertNull($ledger->finishNestedRollback($rb, true));
        $activeAfterRb = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $activeAfterRb);
        self::assertSame(Retention::Drop, $activeAfterRb->retention);

        $settle = $ledger->leaveTurn($outer, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertSame(SettleOp::Commit, $settle->op);
        $settling = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling);
        self::assertSame(Retention::Drop, $settling->retention);

        self::assertNull($ledger->finishSettle($settle, true));
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->ownerKeyOf($actor));
        self::assertFalse($ledger->isDirty($key));

        // T11 + T12 + T17: deactivation requested before failed nested turn -> outer commits then transitions to Clearing
        $outer2 = $this->activate($ledger, $ref, $actor, $states);
        $deact = $ledger->beginDeactivateInstance($actor, $ref);
        self::assertInstanceOf(TurnTicket::class, $deact);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deact, TurnExit::Returned));

        $inner2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $inner2);
        $rb2 = $ledger->leaveTurn($inner2, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb2);
        self::assertNull($ledger->finishNestedRollback($rb2, true));

        $settle2 = $ledger->leaveTurn($outer2, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle2);
        self::assertSame(SettleOp::Commit, $settle2->op);
        $settling2 = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling2);
        self::assertSame(Retention::Clear, $settling2->retention);

        $clear2 = $ledger->finishSettle($settle2, true);
        self::assertInstanceOf(ClearTicket::class, $clear2);
        $ledger->finishClear($clear2, true);
        self::assertNull($ledger->slot($key));
        self::assertFalse($ledger->isDirty($key));
    }

    public function testDirtyKeyPropagatesToClearFirstAndRecoversOrPersistsOnFailure(): void
    {
        $ledger = new KeyLedger();
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $actor = new KeyLedgerTestActor('1');
        $states = $this->dummyStates();

        // Failed commit with Keep marks dirty and vacates without Clearing
        $turnKeep = $this->activate($ledger, $ref, $actor, $states);
        $settleKeep = $ledger->leaveTurn($turnKeep, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settleKeep);
        self::assertNull($ledger->finishSettle($settleKeep, false));
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->ownerKeyOf($actor));
        self::assertTrue($ledger->isDirty($key));

        // Failed commit with Clear marks dirty and returns ClearTicket; failed clear keeps dirty
        $turn = $this->activate($ledger, $ref, $actor, $states);
        $deact = $ledger->beginDeactivateInstance($actor, $ref);
        self::assertInstanceOf(TurnTicket::class, $deact);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deact, TurnExit::Returned));
        $settle = $ledger->leaveTurn($turn, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        $clear = $ledger->finishSettle($settle, false);
        self::assertInstanceOf(ClearTicket::class, $clear);
        self::assertTrue($ledger->isDirty($key));
        $ledger->finishClear($clear, false);
        self::assertTrue($ledger->isDirty($key));

        // Next activation sees clearFirst=true; failing before markPreActivationCleared keeps dirty
        $act1 = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act1);
        self::assertTrue($act1->clearFirst);
        self::assertTrue($ledger->isDirty($key), 'dirty stays until pre-activation clear succeeds');
        self::assertNull($ledger->failActivation($act1));
        self::assertTrue($ledger->isDirty($key));

        // Next activation clears dirty via markPreActivationCleared; failing before resolveStates stays clean
        $act2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act2);
        self::assertTrue($act2->clearFirst);
        $ledger->markPreActivationCleared($act2);
        self::assertFalse($ledger->isDirty($key));
        self::assertNull($ledger->failActivation($act2));
        self::assertFalse($ledger->isDirty($key));

        // Failed rollback with Drop marks dirty and forces Clearing
        $turn2 = $this->activate($ledger, $ref, $actor, $states);
        $settle2 = $ledger->leaveTurn($turn2, TurnExit::Threw);
        self::assertInstanceOf(SettleTicket::class, $settle2);
        $clear2 = $ledger->finishSettle($settle2, false);
        self::assertInstanceOf(ClearTicket::class, $clear2);
        self::assertTrue($ledger->isDirty($key));
        $ledger->finishClear($clear2, true);
        self::assertFalse($ledger->isDirty($key));

        // Activation after markPreActivationCleared that fails with states transitions to Clearing
        $evict = $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref);
        self::assertInstanceOf(EvictTicket::class, $evict);
        $ledger->finishEvict($evict, false);
        self::assertTrue($ledger->isDirty($key));

        $act3 = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act3);
        self::assertTrue($act3->clearFirst);
        $ledger->markPreActivationCleared($act3);
        $ledger->markStatesResolved($act3);
        self::assertNull($ledger->bindInstance($act3, $actor));
        $clear3 = $ledger->failActivation($act3, $states);
        self::assertInstanceOf(ClearTicket::class, $clear3);
        self::assertSame($key, $ledger->ownerKeyOf($actor));
        $ledger->finishClear($clear3, true);
        self::assertNull($ledger->ownerKeyOf($actor));
        self::assertFalse($ledger->isDirty($key));
    }

    public function testStaleAndInvalidTicketsThrowIllegalStateTransition(): void
    {
        $ledger = new KeyLedger();
        $ref = new ActorReference('1', 'LedgerActor');
        $actor1 = new KeyLedgerTestActor('1');
        $actor2 = new KeyLedgerTestActor('1');
        $states = $this->dummyStates();

        $act = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act);

        // Cannot markPreActivationCleared when clearFirst is false
        $this->assertIllegal(static fn() => $ledger->markPreActivationCleared($act));
        // Cannot succeedActivation before bindInstance
        $this->assertIllegal(static fn() => $ledger->succeedActivation($act, $actor1, $states));

        self::assertNull($ledger->bindInstance($act, $actor1));
        // Cannot bindInstance twice
        $this->assertIllegal(static fn() => $ledger->bindInstance($act, $actor2));
        // Cannot succeedActivation with wrong actor
        $this->assertIllegal(static fn() => $ledger->succeedActivation($act, $actor2, $states));

        $turn1 = $ledger->succeedActivation($act, $actor1, $states);
        // ActivationTicket is now stale
        $this->assertIllegal(static fn() => $ledger->markStatesResolved($act));
        $this->assertIllegal(static fn() => $ledger->bindInstance($act, $actor2));
        $this->assertIllegal(static fn() => $ledger->succeedActivation($act, $actor1, $states));
        $this->assertIllegal(static fn() => $ledger->failActivation($act));

        // Same-generation stale TurnTicket rejected even while another turn is open
        $turn2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn2);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($turn2, TurnExit::Returned));
        $this->assertIllegal(static fn() => $ledger->leaveTurn($turn2, TurnExit::Returned));
        $this->assertIllegal(static fn() => $ledger->claimDeactivationHook($turn2));

        // Same-generation stale SettleTicket rejected during a second settlement
        $settle1 = $ledger->leaveTurn($turn1, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle1);
        self::assertNull($ledger->finishSettle($settle1, true));
        $this->assertIllegal(static fn() => $ledger->finishSettle($settle1, true));

        $turn5 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn5);

        // Same-generation stale NestedRollbackTicket rejected during a second nested rollback
        $turn3 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn3);
        $rb1 = $ledger->leaveTurn($turn3, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb1);
        self::assertNull($ledger->finishNestedRollback($rb1, true));
        $this->assertIllegal(static fn() => $ledger->finishNestedRollback($rb1, true));

        $turn4 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn4);
        $rb2 = $ledger->leaveTurn($turn4, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb2);
        $this->assertIllegal(
            static fn() => $ledger->finishNestedRollback($rb1, true),
            'stale nested rollback ticket from earlier step in same generation must be rejected',
        );
        self::assertNull($ledger->finishNestedRollback($rb2, true));

        $settle2 = $ledger->leaveTurn($turn5, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle2);
        $this->assertIllegal(
            static fn() => $ledger->finishSettle($settle1, true),
            'stale settle ticket from earlier turn in same generation must be rejected',
        );
        // Retention is Drop after nested failures -> finishSettle vacates slot
        self::assertNull($ledger->finishSettle($settle2, true));

        // Stale ClearTicket and EvictTicket
        $outerForClear = $this->activate($ledger, $ref, $actor1, $states);
        $deact = $ledger->beginDeactivateInstance($actor1, $ref);
        self::assertInstanceOf(TurnTicket::class, $deact);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deact, TurnExit::Returned));
        $settle3 = $ledger->leaveTurn($outerForClear, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle3);
        $clear = $ledger->finishSettle($settle3, true);
        self::assertInstanceOf(ClearTicket::class, $clear);
        $ledger->finishClear($clear, true);
        $this->assertIllegal(static fn() => $ledger->finishClear($clear, true));

        $evict = $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref);
        self::assertInstanceOf(EvictTicket::class, $evict);
        $ledger->finishEvict($evict, true);
        $this->assertIllegal(static fn() => $ledger->finishEvict($evict, true));

        // Dirty key: cannot succeedActivation without markPreActivationCleared, cannot call markPreActivationCleared twice
        $evictFail = $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref);
        self::assertInstanceOf(EvictTicket::class, $evictFail);
        $ledger->finishEvict($evictFail, false);

        $dirtyAct = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $dirtyAct);
        self::assertTrue($dirtyAct->clearFirst);
        self::assertNull($ledger->bindInstance($dirtyAct, $actor1));
        $this->assertIllegal(static fn() => $ledger->succeedActivation($dirtyAct, $actor1, $states));
        $ledger->markPreActivationCleared($dirtyAct);
        $this->assertIllegal(static fn() => $ledger->markPreActivationCleared($dirtyAct));
        $ledger->unwindActivation($dirtyAct);
    }

    public function testAllSixUnwindTransitionsCleanUpAndAreIdempotent(): void
    {
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $states = $this->dummyStates();

        // 1. unwindActivation (clean unbound vs bound)
        $ledger = new KeyLedger();
        $actClean = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $actClean);
        $ledger->unwindActivation($actClean);
        self::assertNull($ledger->slot($key));
        self::assertFalse($ledger->isDirty($key));
        $ledger->unwindActivation($actClean); // idempotent

        $actor = new KeyLedgerTestActor('1');
        $actBound = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $actBound);
        self::assertNull($ledger->bindInstance($actBound, $actor));
        $ledger->unwindActivation($actBound);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->ownerKeyOf($actor));
        self::assertTrue($ledger->isDirty($key));

        // 2. unwindTurn (sole turn, shared turn, during RollingBackNested, and idempotent after leaveTurn)
        $ledger = new KeyLedger();
        $soleTurn = $this->activate($ledger, $ref, $actor, $states);
        $ledger->unwindTurn($soleTurn);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->ownerKeyOf($actor));
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwindTurn($soleTurn);

        $ledger = new KeyLedger();
        $outer = $this->activate($ledger, $ref, $actor, $states);
        $inner = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $inner);
        $ledger->unwindTurn($inner);
        $slot = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $slot);
        self::assertSame(1, $slot->turns);
        self::assertSame(Retention::Poison, $slot->retention);
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwindTurn($inner); // idempotent while outer is still open!
        $slotAgain = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $slotAgain);
        self::assertSame(1, $slotAgain->turns);

        // unwindTurn after normal leaveTurn is a no-op even while another turn of same gen is open
        $ledger = new KeyLedger();
        $t1 = $this->activate($ledger, $ref, $actor, $states);
        $t2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $t2);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($t2, TurnExit::Returned));
        $ledger->unwindTurn($t2);
        $activeAfter = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $activeAfter);
        self::assertSame(1, $activeAfter->turns);
        self::assertSame(Retention::Keep, $activeAfter->retention);
        self::assertFalse($ledger->isDirty($key));

        // 3. unwindNestedRollback (with remaining turns vs zero turns)
        $t3 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $t3);
        $rb1 = $ledger->leaveTurn($t3, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb1);
        $ledger->unwindNestedRollback($rb1);
        $afterRbUnwind = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $afterRbUnwind);
        self::assertSame(1, $afterRbUnwind->turns);
        self::assertSame(Retention::Poison, $afterRbUnwind->retention);
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwindNestedRollback($rb1);

        // unwindTurn while RollingBackNested reduces turns to 0, then unwindNestedRollback vacates
        $ledger = new KeyLedger();
        $outer2 = $this->activate($ledger, $ref, $actor, $states);
        $inner2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $inner2);
        $rb2 = $ledger->leaveTurn($inner2, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb2);
        $ledger->unwindTurn($outer2);
        $rbSlot = $ledger->slot($key);
        self::assertInstanceOf(RollingBackNested::class, $rbSlot);
        self::assertSame(0, $rbSlot->turns);
        self::assertSame($key, $ledger->ownerKeyOf($actor));
        $ledger->unwindNestedRollback($rb2);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->ownerKeyOf($actor));
        self::assertTrue($ledger->isDirty($key));

        // 4. unwindSettle (and idempotency against a later Settling in the same generation)
        $ledger = new KeyLedger();
        $stTurn1 = $this->activate($ledger, $ref, $actor, $states);
        $settle1 = $ledger->leaveTurn($stTurn1, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle1);
        self::assertNull($ledger->finishSettle($settle1, true));
        $stTurn2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $stTurn2);
        $settle2 = $ledger->leaveTurn($stTurn2, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle2);
        $ledger->unwindSettle($settle1); // must NOT unwind settle2!
        self::assertInstanceOf(Settling::class, $ledger->slot($key));
        self::assertFalse($ledger->isDirty($key));
        $ledger->unwindSettle($settle2);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->ownerKeyOf($actor));
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwindSettle($settle2);

        // 5. unwindClear
        $ledger = new KeyLedger();
        $cTurn = $this->activate($ledger, $ref, $actor, $states);
        $cDeact = $ledger->beginDeactivateInstance($actor, $ref);
        self::assertInstanceOf(TurnTicket::class, $cDeact);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($cDeact, TurnExit::Returned));
        $cSettle = $ledger->leaveTurn($cTurn, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $cSettle);
        $clearTicket = $ledger->finishSettle($cSettle, true);
        self::assertInstanceOf(ClearTicket::class, $clearTicket);
        $ledger->unwindClear($clearTicket);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->ownerKeyOf($actor));
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwindClear($clearTicket);

        // 6. unwindEvict
        $ledger = new KeyLedger();
        $evictTicket = $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref);
        self::assertInstanceOf(EvictTicket::class, $evictTicket);
        $ledger->unwindEvict($evictTicket);
        self::assertNull($ledger->slot($key));
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwindEvict($evictTicket);
    }

    /**
     * Bounded BFS state-graph exploration over a single key (with two actor instances) covering every transition and
     * unwind, asserting all invariants at every reachable state and verifying liveness (every reachable state can
     * reach vacant or idle Active).
     */
    public function testModelBasedStateGraphExplorationPreservesAllInvariants(): void
    {
        $ref = new ActorReference('1', 'ModelActor');
        $key = KeyLedger::keyOf($ref);
        $states = $this->dummyStates();
        $maxTurns = 3;

        // State tuple: [list<string> $trace, string $signature]
        $initialSig = $this->stateSignature(new KeyLedger(), $key, []);
        $visited = [$initialSig => true];
        /** @var list<list<string>> $queue */
        $queue = [[]];
        $exploredStates = 0;
        $transitionsChecked = 0;
        /** @var array<string, true> $seenSlotTypes */
        $seenSlotTypes = [];

        while ($queue !== []) {
            $trace = array_shift($queue);
            ++$exploredStates;

            // Replay $trace on a fresh ledger to get the exact state and live/stale tickets
            [$ledger, $env] = $this->replayTrace($trace, $ref, $states);
            $this->assertInvariants($ledger, $key, $ref, $env);

            $slot = $ledger->slot($key);
            $seenSlotTypes[$slot === null ? 'Vacant' : $slot::class] = true;

            // Verify every reachable state can quiesce (liveness: no stuck slot)
            $this->assertCanReachQuiescence($trace, $ref, $states);

            foreach ($this->availableActions($ledger, $key, $env, $maxTurns) as $action) {
                ++$transitionsChecked;
                $nextTrace = [...$trace, $action];
                [$nextLedger, $nextEnv] = $this->replayTrace($nextTrace, $ref, $states);
                $this->assertInvariants($nextLedger, $key, $ref, $nextEnv);

                // Verify stale tickets from $env never mutate $nextLedger
                $this->assertStaleTicketsDoNotMutate($nextLedger, $key, $nextEnv, $states);

                $sig = $this->stateSignature($nextLedger, $key, $nextEnv['openTurns']);
                if (!array_key_exists($sig, $visited)) {
                    $visited[$sig] = true;
                    $queue[] = $nextTrace;
                }
            }
        }

        // Confirm the exploration visited every single slot variant plus Vacant
        self::assertArrayHasKey('Vacant', $seenSlotTypes);
        self::assertArrayHasKey(Activating::class, $seenSlotTypes);
        self::assertArrayHasKey(Active::class, $seenSlotTypes);
        self::assertArrayHasKey(RollingBackNested::class, $seenSlotTypes);
        self::assertArrayHasKey(Settling::class, $seenSlotTypes);
        self::assertArrayHasKey(Clearing::class, $seenSlotTypes);
        self::assertArrayHasKey(Evicting::class, $seenSlotTypes);
        self::assertGreaterThan(60, $exploredStates);
        self::assertGreaterThan(300, $transitionsChecked);
    }

    /**
     * Two-key, two-instance model exploration checking cross-key isolation and `$byInstance` bijection under
     * concurrent reuse attempts and interleaved lifecycles.
     */
    public function testTwoKeyModelExplorationPreservesInstanceBijection(): void
    {
        $refA = new ActorReference('a', 'ModelActor');
        $refB = new ActorReference('b', 'ModelActor');
        $keyA = KeyLedger::keyOf($refA);
        $keyB = KeyLedger::keyOf($refB);
        $actor1 = new KeyLedgerTestActor('1');
        $actor2 = new KeyLedgerTestActor('2');
        $states = $this->dummyStates();

        $ledger = new KeyLedger();

        // A activates with actor1, B activates concurrently
        $actA = $ledger->admitTurn($refA);
        self::assertInstanceOf(ActivationTicket::class, $actA);
        $actB = $ledger->admitTurn($refB);
        self::assertInstanceOf(ActivationTicket::class, $actB);

        self::assertNull($ledger->bindInstance($actA, $actor1));
        self::assertSame($keyA, $ledger->bindInstance($actB, $actor1), 'D1 rejects actor1 for B while A holds it');
        self::assertNull($ledger->bindInstance($actB, $actor2));
        self::assertSame(2, $ledger->slotCount());
        self::assertSame(2, $ledger->heldInstanceCount());
        self::assertSame($keyA, $ledger->ownerKeyOf($actor1));
        self::assertSame($keyB, $ledger->ownerKeyOf($actor2));

        // Succeed both, fail/unwind A while B keeps running untouched
        $turnA = $ledger->succeedActivation($actA, $actor1, $states);
        $turnB = $ledger->succeedActivation($actB, $actor2, $states);
        $ledger->unwindTurn($turnA);

        self::assertNull($ledger->slot($keyA));
        self::assertTrue($ledger->isDirty($keyA));
        self::assertNull($ledger->ownerKeyOf($actor1));
        self::assertInstanceOf(Active::class, $ledger->slot($keyB));
        self::assertFalse($ledger->isDirty($keyB));
        self::assertSame($keyB, $ledger->ownerKeyOf($actor2));
        self::assertSame(1, $ledger->heldInstanceCount());

        // B commits normally and stays idle
        $settleB = $ledger->leaveTurn($turnB, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settleB);
        self::assertNull($ledger->finishSettle($settleB, true));
        self::assertSame($keyB, $ledger->ownerKeyOf($actor2));

        // A re-activates dirty with clearFirst=true and reuses actor1 cleanly
        $actA2 = $ledger->admitTurn($refA);
        self::assertInstanceOf(ActivationTicket::class, $actA2);
        self::assertTrue($actA2->clearFirst);
        $ledger->markPreActivationCleared($actA2);
        self::assertNull($ledger->bindInstance($actA2, $actor1));
        $turnA2 = $ledger->succeedActivation($actA2, $actor1, $states);
        self::assertFalse($ledger->isDirty($keyA));
        self::assertSame(2, $ledger->heldInstanceCount());

        // Deactivate B by instance while A is active -> only B retires
        $deactB = $ledger->beginDeactivateInstance($actor2, $refA);
        self::assertInstanceOf(TurnTicket::class, $deactB);
        self::assertSame($keyB, $deactB->key);
        $settleB2 = $ledger->leaveTurn($deactB, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settleB2);
        $clearB = $ledger->finishSettle($settleB2, true);
        self::assertInstanceOf(ClearTicket::class, $clearB);
        $ledger->finishClear($clearB, true);

        self::assertNull($ledger->slot($keyB));
        self::assertNull($ledger->ownerKeyOf($actor2));
        self::assertInstanceOf(Active::class, $ledger->slot($keyA));
        self::assertSame($keyA, $ledger->ownerKeyOf($actor1));
        self::assertSame(1, $ledger->heldInstanceCount());
        $ledger->unwindTurn($turnA2);
    }

    /**
     * @param array<string, ActorState> $states
     */
    private function activate(KeyLedger $ledger, ActorReference $ref, Actor $actor, array $states): TurnTicket
    {
        $ticket = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $ticket);
        if ($ticket->clearFirst) {
            $ledger->markPreActivationCleared($ticket);
        }
        self::assertNull($ledger->bindInstance($ticket, $actor));
        $ledger->markStatesResolved($ticket);

        return $ledger->succeedActivation($ticket, $actor, $states);
    }

    /** @return array<string, ActorState> */
    private function dummyStates(): array
    {
        return ['state' => new ReflectionClass(KeyLedgerTestState::class)->newInstanceWithoutConstructor()];
    }

    /** @param callable(): mixed $fn */
    private function assertBusy(callable $fn, ActorReference $expectedReference): void
    {
        try {
            $fn();
            self::fail('Expected ActorBusy to be thrown');
        } catch (ActorBusy $busy) {
            self::assertSame($expectedReference->getActorType(), $busy->reference->getActorType());
            self::assertSame($expectedReference->getActorId(), $busy->reference->getActorId());
        }
    }

    /** @param callable(): mixed $fn */
    private function assertIllegal(callable $fn, string $message = 'Expected IllegalStateTransition to be thrown'): void
    {
        try {
            $fn();
            self::fail($message);
        } catch (IllegalStateTransition) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @param list<string> $trace
     * @param array<string, ActorState> $states
     * @return array{
     *     0: KeyLedger,
     *     1: array{
     *         actor1: KeyLedgerTestActor,
     *         actor2: KeyLedgerTestActor,
     *         activation: ?ActivationTicket,
     *         openTurns: array<int, TurnTicket>,
     *         rollback: ?NestedRollbackTicket,
     *         settle: ?SettleTicket,
     *         clear: ?ClearTicket,
     *         evict: ?EvictTicket,
     *         stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|ClearTicket|EvictTicket>,
     *         expectDirty: bool,
     *     }
     * }
     */
    private function replayTrace(array $trace, ActorReference $ref, array $states): array
    {
        $ledger = new KeyLedger();
        $env = [
            'actor1' => new KeyLedgerTestActor('1'),
            'actor2' => new KeyLedgerTestActor('1'),
            'activation' => null,
            'openTurns' => [],
            'rollback' => null,
            'settle' => null,
            'clear' => null,
            'evict' => null,
            'stale' => [],
            'expectDirty' => false,
        ];

        foreach ($trace as $action) {
            $this->applyAction($ledger, $env, $action, $ref, $states);
        }

        return [$ledger, $env];
    }

    /**
     * @param array{
     *     actor1: KeyLedgerTestActor,
     *     actor2: KeyLedgerTestActor,
     *     activation: ?ActivationTicket,
     *     openTurns: array<int, TurnTicket>,
     *     rollback: ?NestedRollbackTicket,
     *     settle: ?SettleTicket,
     *     clear: ?ClearTicket,
     *     evict: ?EvictTicket,
     *     stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|ClearTicket|EvictTicket>,
     *     expectDirty: bool,
     * } $env
     * @param array<string, ActorState> $states
     */
    private function applyAction(
        KeyLedger $ledger,
        array &$env,
        string $action,
        ActorReference $ref,
        array $states,
    ): void {
        switch ($action) {
            case 'admitTurn':
                $res = $ledger->admitTurn($ref);
                if ($res instanceof ActivationTicket) {
                    $env['activation'] = $res;
                } else {
                    $env['openTurns'][$res->turnId] = $res;
                }
                return;

            case 'beginDeactivateInstanceHeld':
                $res = $ledger->beginDeactivateInstance($env['actor1'], $ref);
                self::assertInstanceOf(TurnTicket::class, $res);
                $env['openTurns'][$res->turnId] = $res;
                return;

            case 'beginDeactivateInstanceUnheld':
                $res = $ledger->beginDeactivateInstance($env['actor2'], $ref);
                if ($res instanceof EvictTicket) {
                    $env['evict'] = $res;
                } else {
                    self::assertInstanceOf(UnheldLiveCollision::class, $res);
                    $ledger->finishUnheldCollision($res);
                }
                return;

            case 'markPreActivationCleared':
                self::assertNotNull($env['activation']);
                $ledger->markPreActivationCleared($env['activation']);
                $env['expectDirty'] = false;
                return;

            case 'bindInstance':
                self::assertNotNull($env['activation']);
                self::assertNull($ledger->bindInstance($env['activation'], $env['actor1']));
                return;

            case 'markStatesResolved':
                self::assertNotNull($env['activation']);
                $ledger->markStatesResolved($env['activation']);
                return;

            case 'succeedActivation':
                self::assertNotNull($env['activation']);
                $ticket = $env['activation'];
                $turn = $ledger->succeedActivation($ticket, $env['actor1'], $states);
                $env['stale'][] = $ticket;
                $env['activation'] = null;
                $env['openTurns'][$turn->turnId] = $turn;
                $env['expectDirty'] = false;
                return;

            case 'failActivationEmpty':
            case 'failActivationStates':
                self::assertNotNull($env['activation']);
                $ticket = $env['activation'];
                $slotBefore = $ledger->slot($ticket->key);
                self::assertInstanceOf(Activating::class, $slotBefore);
                $passedStates = $action === 'failActivationStates' ? $states : [];
                $clear = $ledger->failActivation($ticket, $passedStates);
                $env['stale'][] = $ticket;
                $env['activation'] = null;
                if ($clear !== null) {
                    $env['clear'] = $clear;
                } elseif (
                    $slotBefore->clearFirst && !$slotBefore->preActivationCleared
                    || $slotBefore->deferredClear
                    || $slotBefore->statesResolved
                    || $passedStates !== []
                ) {
                    $env['expectDirty'] = true;
                }
                return;

            case 'unwindActivation':
                self::assertNotNull($env['activation']);
                $ticket = $env['activation'];
                $slotBefore = $ledger->slot($ticket->key);
                self::assertInstanceOf(Activating::class, $slotBefore);
                $ledger->unwindActivation($ticket);
                $env['stale'][] = $ticket;
                $env['activation'] = null;
                if (
                    $slotBefore->clearFirst
                    || $slotBefore->statesResolved
                    || $slotBefore->deferredClear
                    || $slotBefore->actor !== null
                ) {
                    $env['expectDirty'] = true;
                }
                return;

            case 'claimDeactivationHook':
                $turn = reset($env['openTurns']);
                self::assertInstanceOf(TurnTicket::class, $turn);
                $ledger->claimDeactivationHook($turn);
                return;

            case 'leaveTurnReturned':
            case 'leaveTurnThrew':
                $turn = array_pop($env['openTurns']);
                self::assertInstanceOf(TurnTicket::class, $turn);
                $exit = $action === 'leaveTurnReturned' ? TurnExit::Returned : TurnExit::Threw;
                $decision = $ledger->leaveTurn($turn, $exit);
                $env['stale'][] = $turn;
                if ($decision instanceof NestedRollbackTicket) {
                    $env['rollback'] = $decision;
                } elseif ($decision instanceof SettleTicket) {
                    $env['settle'] = $decision;
                } elseif ($decision instanceof PoisonedTurn) {
                    $env['expectDirty'] = true;
                }
                return;

            case 'unwindTurn':
                $turn = array_pop($env['openTurns']);
                self::assertInstanceOf(TurnTicket::class, $turn);
                $ledger->unwindTurn($turn);
                $env['stale'][] = $turn;
                $env['expectDirty'] = true;
                return;

            case 'finishNestedRollbackOk':
            case 'finishNestedRollbackFail':
                self::assertNotNull($env['rollback']);
                $rb = $env['rollback'];
                $ok = $action === 'finishNestedRollbackOk';
                $settle = $ledger->finishNestedRollback($rb, $ok);
                $env['stale'][] = $rb;
                $env['rollback'] = null;
                if (!$ok) {
                    $env['expectDirty'] = true;
                }
                if ($settle !== null) {
                    $env['settle'] = $settle;
                }
                return;

            case 'unwindNestedRollback':
                self::assertNotNull($env['rollback']);
                $rb = $env['rollback'];
                $ledger->unwindNestedRollback($rb);
                $env['stale'][] = $rb;
                $env['rollback'] = null;
                $env['expectDirty'] = true;
                return;

            case 'finishSettleOk':
            case 'finishSettleFail':
                self::assertNotNull($env['settle']);
                $settle = $env['settle'];
                $ok = $action === 'finishSettleOk';
                $clear = $ledger->finishSettle($settle, $ok);
                $env['stale'][] = $settle;
                $env['settle'] = null;
                if (!$ok) {
                    $env['expectDirty'] = true;
                }
                if ($clear !== null) {
                    $env['clear'] = $clear;
                }
                return;

            case 'unwindSettle':
                self::assertNotNull($env['settle']);
                $settle = $env['settle'];
                $ledger->unwindSettle($settle);
                $env['stale'][] = $settle;
                $env['settle'] = null;
                $env['expectDirty'] = true;
                return;

            case 'finishClearOk':
            case 'finishClearFail':
                self::assertNotNull($env['clear']);
                $clear = $env['clear'];
                $ok = $action === 'finishClearOk';
                $ledger->finishClear($clear, $ok);
                $env['stale'][] = $clear;
                $env['clear'] = null;
                $env['expectDirty'] = !$ok;
                return;

            case 'unwindClear':
                self::assertNotNull($env['clear']);
                $clear = $env['clear'];
                $ledger->unwindClear($clear);
                $env['stale'][] = $clear;
                $env['clear'] = null;
                $env['expectDirty'] = true;
                return;

            case 'finishEvictOk':
            case 'finishEvictFail':
                self::assertNotNull($env['evict']);
                $evict = $env['evict'];
                $ok = $action === 'finishEvictOk';
                $ledger->finishEvict($evict, $ok);
                $env['stale'][] = $evict;
                $env['evict'] = null;
                $env['expectDirty'] = !$ok;
                return;

            case 'unwindEvict':
                self::assertNotNull($env['evict']);
                $evict = $env['evict'];
                $ledger->unwindEvict($evict);
                $env['stale'][] = $evict;
                $env['evict'] = null;
                $env['expectDirty'] = true;
                return;
        }

        self::fail("Unknown model action: {$action}");
    }

    /**
     * @param array{
     *     actor1: KeyLedgerTestActor,
     *     actor2: KeyLedgerTestActor,
     *     activation: ?ActivationTicket,
     *     openTurns: array<int, TurnTicket>,
     *     rollback: ?NestedRollbackTicket,
     *     settle: ?SettleTicket,
     *     clear: ?ClearTicket,
     *     evict: ?EvictTicket,
     *     stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|ClearTicket|EvictTicket>,
     *     expectDirty: bool,
     * } $env
     * @return list<string>
     */
    private function availableActions(KeyLedger $ledger, string $key, array $env, int $maxTurns): array
    {
        $slot = $ledger->slot($key);
        $actions = [];

        if ($slot === null) {
            return ['admitTurn', 'beginDeactivateInstanceUnheld'];
        }

        if ($slot instanceof Activating) {
            if ($slot->clearFirst && !$slot->preActivationCleared) {
                $actions[] = 'markPreActivationCleared';
            }
            if ($slot->actor === null) {
                $actions[] = 'bindInstance';
            }
            if (!$slot->statesResolved) {
                $actions[] = 'markStatesResolved';
            }
            if ($slot->actor !== null && (!$slot->clearFirst || $slot->preActivationCleared)) {
                $actions[] = 'succeedActivation';
            }
            if (!$slot->deferredClear) {
                $actions[] = 'beginDeactivateInstanceUnheld';
            }
            $actions[] = 'failActivationEmpty';
            $actions[] = 'failActivationStates';
            $actions[] = 'unwindActivation';

            return $actions;
        }

        if ($slot instanceof Active) {
            if ($slot->turns < $maxTurns) {
                $actions[] = 'admitTurn';
                $actions[] = 'beginDeactivateInstanceHeld';
            }
            $actions[] = 'beginDeactivateInstanceUnheld';
            if ($slot->turns > 0) {
                if (!$slot->hookCalled && $slot->retention->atLeast(Retention::Clear)) {
                    $actions[] = 'claimDeactivationHook';
                }
                $actions[] = 'leaveTurnReturned';
                $actions[] = 'leaveTurnThrew';
                $actions[] = 'unwindTurn';
            }

            return $actions;
        }

        if ($slot instanceof RollingBackNested) {
            if ($slot->turns > 0) {
                $actions[] = 'leaveTurnReturned';
                $actions[] = 'leaveTurnThrew';
                $actions[] = 'unwindTurn';
            }
            $actions[] = 'finishNestedRollbackOk';
            $actions[] = 'finishNestedRollbackFail';
            $actions[] = 'unwindNestedRollback';

            return $actions;
        }

        if ($slot instanceof Settling) {
            return ['finishSettleOk', 'finishSettleFail', 'unwindSettle'];
        }

        if ($slot instanceof Clearing) {
            return ['finishClearOk', 'finishClearFail', 'unwindClear'];
        }

        return ['finishEvictOk', 'finishEvictFail', 'unwindEvict'];
    }

    /**
     * @param array{
     *     actor1: KeyLedgerTestActor,
     *     actor2: KeyLedgerTestActor,
     *     activation: ?ActivationTicket,
     *     openTurns: array<int, TurnTicket>,
     *     rollback: ?NestedRollbackTicket,
     *     settle: ?SettleTicket,
     *     clear: ?ClearTicket,
     *     evict: ?EvictTicket,
     *     stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|ClearTicket|EvictTicket>,
     *     expectDirty: bool,
     * } $env
     */
    private function assertInvariants(KeyLedger $ledger, string $key, ActorReference $ref, array $env): void
    {
        $slot = $ledger->slot($key);

        // Invariant 1: at most one slot per key
        self::assertSame($slot === null ? 0 : 1, $ledger->slotCount());

        // Invariant 2: $byInstance bijectively matches instances held in live slots
        $heldActor = match (true) {
            $slot instanceof Activating, $slot instanceof Clearing => $slot->actor,
            $slot instanceof Active, $slot instanceof RollingBackNested, $slot instanceof Settling => $slot->actor,
            default => null,
        };
        if ($heldActor === null) {
            self::assertSame(0, $ledger->heldInstanceCount());
            self::assertNull($ledger->ownerKeyOf($env['actor1']));
            self::assertNull($ledger->ownerKeyOf($env['actor2']));
        } else {
            self::assertSame(1, $ledger->heldInstanceCount());
            self::assertSame($key, $ledger->ownerKeyOf($heldActor));
            $other = $heldActor === $env['actor1'] ? $env['actor2'] : $env['actor1'];
            self::assertNull($ledger->ownerKeyOf($other));
        }

        // Invariant 3: turn accounting matches open TurnTickets
        if ($slot instanceof Active || $slot instanceof RollingBackNested) {
            self::assertSame(count($env['openTurns']), $slot->turns);
            self::assertSame(count($env['openTurns']), count($slot->openTurns));
            foreach ($env['openTurns'] as $turnId => $ticket) {
                self::assertArrayHasKey($turnId, $slot->openTurns);
                self::assertSame($slot->gen, $ticket->gen);
            }
        } else {
            self::assertSame([], $env['openTurns']);
        }

        // Invariant 4: exclusive phases refuse admitTurn and held/evicting deactivateInstance
        if ($slot !== null && !$slot instanceof Active) {
            $dirtyBefore = $ledger->isDirty($key);
            $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
            if ($heldActor !== null) {
                $this->assertBusy(
                    static fn() => $ledger->beginDeactivateInstance($heldActor, new ActorReference('x', 'Other')),
                    $slot->reference,
                );
            }
            if ($slot instanceof Evicting) {
                $this->assertBusy(static fn() => $ledger->beginDeactivateInstance($env['actor2'], $ref), $ref);
            }
            if ($slot instanceof RollingBackNested || $slot instanceof Settling || $slot instanceof Clearing) {
                $collision = $ledger->beginDeactivateInstance($env['actor2'], $ref);
                self::assertInstanceOf(UnheldLiveCollision::class, $collision);
                self::assertFalse($collision->deferredToActivation);
                $ledger->finishUnheldCollision($collision);
            }
            self::assertSame($slot, $ledger->slot($key));
            self::assertSame($dirtyBefore, $ledger->isDirty($key));
        }

        self::assertSame($slot instanceof Evicting ? 1 : 0, $ledger->unheldDeactivatingCount());

        // Invariant 5: dirty flag matches expected model state
        self::assertSame($env['expectDirty'], $ledger->isDirty($key));
    }

    /**
     * @param array{
     *     actor1: KeyLedgerTestActor,
     *     actor2: KeyLedgerTestActor,
     *     activation: ?ActivationTicket,
     *     openTurns: array<int, TurnTicket>,
     *     rollback: ?NestedRollbackTicket,
     *     settle: ?SettleTicket,
     *     clear: ?ClearTicket,
     *     evict: ?EvictTicket,
     *     stale: list<ActivationTicket|TurnTicket|NestedRollbackTicket|SettleTicket|ClearTicket|EvictTicket>,
     *     expectDirty: bool,
     * } $env
     * @param array<string, ActorState> $states
     */
    private function assertStaleTicketsDoNotMutate(KeyLedger $ledger, string $key, array $env, array $states): void
    {
        // Test the most recent stale tickets (sufficient to cover both same-gen and prior-gen staleness)
        $recent = array_slice($env['stale'], -3);
        $slotBefore = $ledger->slot($key);
        $dirtyBefore = $ledger->isDirty($key);
        $heldBefore = $ledger->heldInstanceCount();

        foreach ($recent as $ticket) {
            if ($ticket instanceof ActivationTicket) {
                $this->assertIllegal(static fn() => $ledger->succeedActivation($ticket, $env['actor1'], $states));
                $this->assertIllegal(static fn() => $ledger->failActivation($ticket));
                $ledger->unwindActivation($ticket);
            } elseif ($ticket instanceof TurnTicket) {
                $this->assertIllegal(static fn() => $ledger->leaveTurn($ticket, TurnExit::Returned));
                $this->assertIllegal(static fn() => $ledger->claimDeactivationHook($ticket));
                $ledger->unwindTurn($ticket);
            } elseif ($ticket instanceof NestedRollbackTicket) {
                $this->assertIllegal(static fn() => $ledger->finishNestedRollback($ticket, true));
                $ledger->unwindNestedRollback($ticket);
            } elseif ($ticket instanceof SettleTicket) {
                $this->assertIllegal(static fn() => $ledger->finishSettle($ticket, true));
                $ledger->unwindSettle($ticket);
            } elseif ($ticket instanceof ClearTicket) {
                $this->assertIllegal(static fn() => $ledger->finishClear($ticket, true));
                $ledger->unwindClear($ticket);
            } else {
                $this->assertIllegal(static fn() => $ledger->finishEvict($ticket, true));
                $ledger->unwindEvict($ticket);
            }

            self::assertSame($slotBefore, $ledger->slot($key));
            self::assertSame($dirtyBefore, $ledger->isDirty($key));
            self::assertSame($heldBefore, $ledger->heldInstanceCount());
        }
    }

    /**
     * Verifies liveness: every reachable state can return to vacant or idle `Active(turns: 0)` via unwinds.
     *
     * @param list<string> $trace
     * @param array<string, ActorState> $states
     */
    private function assertCanReachQuiescence(array $trace, ActorReference $ref, array $states): void
    {
        [$ledger, $env] = $this->replayTrace($trace, $ref, $states);
        $key = KeyLedger::keyOf($ref);

        if ($env['activation'] !== null) {
            $ledger->unwindActivation($env['activation']);
        }
        foreach ($env['openTurns'] as $turn) {
            $ledger->unwindTurn($turn);
        }
        if ($env['rollback'] !== null) {
            $ledger->unwindNestedRollback($env['rollback']);
        }
        if ($env['settle'] !== null) {
            $ledger->unwindSettle($env['settle']);
        }
        if ($env['clear'] !== null) {
            $ledger->unwindClear($env['clear']);
        }
        if ($env['evict'] !== null) {
            $ledger->unwindEvict($env['evict']);
        }

        $slot = $ledger->slot($key);
        self::assertTrue(
            $slot === null || $slot instanceof Active && $slot->turns === 0,
            'Every reachable state must be able to reach Vacant or idle Active(turns: 0)',
        );
    }

    /**
     * Canonical state signature (generation-agnostic) for bounded state-graph deduplication.
     *
     * @param array<int, TurnTicket> $openTurns
     */
    private function stateSignature(KeyLedger $ledger, string $key, array $openTurns): string
    {
        $dirty = $ledger->isDirty($key) ? 'D' : 'C';
        $slot = $ledger->slot($key);
        if ($slot === null) {
            return "Vacant:{$dirty}";
        }

        if ($slot instanceof Activating) {
            return sprintf(
                'Activating:%s:cf=%d:act=%d:pac=%d:sr=%d:dc=%d',
                $dirty,
                (int) $slot->clearFirst,
                (int) ($slot->actor !== null),
                (int) $slot->preActivationCleared,
                (int) $slot->statesResolved,
                (int) $slot->deferredClear,
            );
        }

        if ($slot instanceof Active) {
            return sprintf(
                'Active:%s:t=%d:r=%d:h=%d:ot=%d',
                $dirty,
                $slot->turns,
                $slot->retention->value,
                (int) $slot->hookCalled,
                count($openTurns),
            );
        }

        if ($slot instanceof RollingBackNested) {
            return sprintf(
                'RollingBackNested:%s:t=%d:r=%d:h=%d:ot=%d',
                $dirty,
                $slot->turns,
                $slot->retention->value,
                (int) $slot->hookCalled,
                count($openTurns),
            );
        }

        if ($slot instanceof Settling) {
            return sprintf('Settling:%s:op=%s:r=%d', $dirty, $slot->op->name, $slot->retention->value);
        }

        if ($slot instanceof Clearing) {
            return sprintf('Clearing:%s:act=%d', $dirty, (int) ($slot->actor !== null));
        }

        return "Evicting:{$dirty}";
    }

    /**
     * Only the exact `ActorBusy` with which the base refused the callback's own reference object, before the loan ran,
     * is its refusal: not an equal exception, not a refusal for another reference, and not one after the loan ran.
     */
    public function testCallbackLoanRecognizesOnlyTheRefusalOfItsOwnReferenceBeforeItRan(): void
    {
        $reference = new ActorReference('1', 'LedgerActor');
        $loan = new CallbackLoan($reference, static fn() => null);
        $refusal = new ActorBusy($reference);

        $otherReference = new ActorReference('1', 'LedgerActor');
        $otherRefusal = new ActorBusy($otherReference);
        $loan->refuse($otherReference, $otherRefusal);
        self::assertFalse($loan->wasRefusedWith($otherRefusal), 'the refusal came from a different reference object');

        $loan->refuse($reference, $refusal);
        self::assertTrue($loan->wasRefusedWith($refusal));
        self::assertFalse($loan->wasRefusedWith(new ActorBusy($reference)), 'an equal exception is another one');

        $loan(new KeyLedgerTestActor('1'));
        self::assertFalse($loan->wasRefusedWith($refusal), 'an override retried, and the loan ran');
        $loan->refuse($reference, $refusal);
        self::assertFalse($loan->wasRefusedWith($refusal), 'refused after it ran');
    }

    /**
     * D7: Only the exact `NotFound` with which the base failed lookup or activation for the callback's own reference
     * object, before the loan ran, is attributed to the callback: not an equal exception, not a failure for another
     * reference, and not one after the loan ran.
     */
    public function testCallbackLoanRecognizesOnlyTheNotFoundOfItsOwnReferenceBeforeItRan(): void
    {
        $reference = new ActorReference('1', 'LedgerActor');
        $loan = new CallbackLoan($reference, static fn() => null);
        $notFound = new NotFound('actor not found');

        $otherReference = new ActorReference('1', 'LedgerActor');
        $otherNotFound = new NotFound('actor not found');
        $loan->notFound($otherReference, $otherNotFound);
        self::assertFalse($loan->wasNotFoundWith($otherNotFound), 'the failure came from a different reference object');

        $loan->notFound($reference, $notFound);
        self::assertTrue($loan->wasNotFoundWith($notFound));
        self::assertFalse($loan->wasNotFoundWith(new NotFound('actor not found')), 'an equal exception is another one');

        $laterNotFound = new NotFound('second failure');
        $loan->notFound($reference, $laterNotFound);
        self::assertFalse($loan->wasNotFoundWith($notFound), 'a later failure replaces an earlier one');
        self::assertTrue($loan->wasNotFoundWith($laterNotFound));

        $loan(new KeyLedgerTestActor('1'));
        self::assertFalse($loan->wasNotFoundWith($laterNotFound), 'an override retried, and the loan ran');
        $loan->notFound($reference, $notFound);
        self::assertFalse($loan->wasNotFoundWith($notFound), 'failed after it ran');
    }
}
