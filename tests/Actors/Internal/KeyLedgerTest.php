<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Internal\Activating;
use Dapr\Actors\Internal\ActivationTicket;
use Dapr\Actors\Internal\Active;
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
use Dapr\Tests\Fixtures\KeyLedger\KeyLedgerTestActor;
use JsonException;

final class KeyLedgerTest extends KeyLedgerTestCase
{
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
        self::assertFalse($act->clearFirst);
        self::assertInstanceOf(Activating::class, $ledger->slot($key));
        self::assertNull($ledger->holderOf($actor));

        self::assertNull($ledger->bindInstance($act, $actor));
        self::assertSame($key, $ledger->holderOf($actor)?->key);
        self::assertSame(1, $this->holderCount($ledger));

        $ledger->markStatesResolved($act);
        $activating = $ledger->slot($key);
        self::assertInstanceOf(Activating::class, $activating);
        self::assertTrue($activating->statesResolved);
        self::assertSame($actor, $activating->actor());

        $turn1 = $ledger->succeedActivation($act, $actor, $states);
        self::assertSame(1, $turn1->turnId);
        self::assertFalse($turn1->isDeactivationTurn);
        self::assertFalse($turn1->warnDeferredCollision);
        self::assertSame($actor, $turn1->actor);
        self::assertFalse($ledger->claimDeactivationHook($turn1));

        $active = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $active);
        self::assertCount(1, $active->openTurns);
        self::assertSame(Retention::Keep, $active->retention);
        self::assertFalse($active->hookCalled);

        $settle = $ledger->leaveTurn($turn1, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertSame(SettleOp::Commit, $settle->op);
        $settling = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling);
        self::assertSame(Retention::Keep, $settling->active->retention);

        self::assertNull($ledger->finishSettle($settle, true));
        $idle = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $idle);
        self::assertCount(0, $idle->openTurns);
        self::assertSame(Retention::Keep, $idle->retention);
        self::assertFalse($idle->hookCalled);
        self::assertSame($key, $ledger->holderOf($actor)?->key);

        $turn2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn2);
        self::assertSame($actor, $turn2->actor);
        self::assertSame(2, $turn2->turnId);
        self::assertFalse($turn2->isDeactivationTurn);
        self::assertSame(1, $this->slotCount($ledger));
    }

    public function testExclusivePhasesRefuseConcurrentAdmissionAndDeactivationWithActorBusy(): void
    {
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $states = $this->dummyStates();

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

        $turn1 = $ledger->succeedActivation($act, $actor, $states);
        $turn2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn2);
        $rb = $ledger->leaveTurn($turn2, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb);
        self::assertInstanceOf(RollingBackNested::class, $ledger->slot($key));
        $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
        $this->assertBusy(static fn() => $ledger->beginDeactivateInstance($actor, $ref), $ref);

        self::assertNull($ledger->finishNestedRollback($rb, true));
        $deactTurn = $ledger->beginDeactivateInstance($actor, $ref);
        self::assertInstanceOf(TurnTicket::class, $deactTurn);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deactTurn, TurnExit::Returned));
        $settle = $ledger->leaveTurn($turn1, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertInstanceOf(Settling::class, $ledger->slot($key));
        $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
        $this->assertBusy(static fn() => $ledger->beginDeactivateInstance($actor, $ref), $ref);

        $clear = $ledger->finishSettle($settle, true);
        self::assertInstanceOf(ClearTicket::class, $clear);
        self::assertInstanceOf(Clearing::class, $ledger->slot($key));
        $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
        $this->assertBusy(static fn() => $ledger->beginDeactivateInstance($actor, $ref), $ref);
        $ledger->finishClear($clear, true);
        self::assertNull($ledger->slot($key));

        $evict = $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref);
        self::assertInstanceOf(EvictTicket::class, $evict);
        self::assertInstanceOf(Evicting::class, $ledger->slot($key));
        $this->assertBusy(static fn() => $ledger->admitTurn($ref), $ref);
        $this->assertBusy(static fn() => $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref), $ref);
        $ledger->finishClear($evict, true);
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

        $actB = $ledger->admitTurn($refB);
        self::assertInstanceOf(ActivationTicket::class, $actB);
        self::assertSame($keyA, $ledger->bindInstance($actB, $shared));
        self::assertSame($keyA, $ledger->holderOf($shared)?->key);
        self::assertNull($ledger->failActivation($actB));
        self::assertNull($ledger->slot($keyB));
        self::assertSame($keyA, $ledger->holderOf($shared)?->key, 'Failing B must not release A');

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

        $ledger->finishClear($clearA, true);
        self::assertNull($ledger->holderOf($shared));
        self::assertSame(0, $this->holderCount($ledger));

        $actB3 = $ledger->admitTurn($refB);
        self::assertInstanceOf(ActivationTicket::class, $actB3);
        self::assertNull($ledger->bindInstance($actB3, $shared));
        self::assertSame($keyB, $ledger->holderOf($shared)?->key);

        $turnB = $ledger->succeedActivation($actB3, $shared, $states);
        $settleB = $ledger->leaveTurn($turnB, TurnExit::Threw);
        self::assertInstanceOf(SettleTicket::class, $settleB);
        self::assertSame(SettleOp::RollBack, $settleB->op);
        $settlingB = $ledger->slot($keyB);
        self::assertInstanceOf(Settling::class, $settlingB);
        self::assertSame(Retention::Drop, $settlingB->active->retention);
        self::assertNull($ledger->finishSettle($settleB, true));
        self::assertNull($ledger->holderOf($shared));

        $actA2 = $ledger->admitTurn($refA);
        self::assertInstanceOf(ActivationTicket::class, $actA2);
        self::assertNull($ledger->bindInstance($actA2, $shared));
        self::assertSame($keyA, $ledger->holderOf($shared)?->key);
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

        $rb = $ledger->leaveTurn($inner, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb);
        $slot = $ledger->slot($key);
        self::assertInstanceOf(RollingBackNested::class, $slot);
        self::assertCount(1, $slot->active->openTurns);

        self::assertFalse($ledger->claimDeactivationHook($outer));

        $outerDecision = $ledger->leaveTurn($outer, TurnExit::Returned);
        self::assertInstanceOf(PoisonedTurn::class, $outerDecision);
        self::assertTrue($ledger->isDirty($key));
        $slotAfterOuter = $ledger->slot($key);
        self::assertInstanceOf(RollingBackNested::class, $slotAfterOuter);
        self::assertCount(0, $slotAfterOuter->active->openTurns);
        self::assertSame(Retention::Poison, $slotAfterOuter->active->retention);

        $settle = $ledger->finishNestedRollback($rb, true);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertSame(SettleOp::RollBack, $settle->op);
        $settling = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling);
        self::assertSame(Retention::Poison, $settling->active->retention);

        $clear = $ledger->finishSettle($settle, true);
        self::assertInstanceOf(ClearTicket::class, $clear);
        $ledger->finishClear($clear, true);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->holderOf($actor));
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

        self::assertNull($ledger->finishNestedRollback($rb, false));
        self::assertTrue($ledger->isDirty($key));
        $active = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $active);
        self::assertSame(Retention::Poison, $active->retention);
        self::assertCount(2, $active->openTurns);

        self::assertInstanceOf(PoisonedTurn::class, $ledger->leaveTurn($mid, TurnExit::Returned));

        $settle = $ledger->leaveTurn($outer, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertSame(SettleOp::RollBack, $settle->op);
        $settling = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling);
        self::assertSame(Retention::Poison, $settling->active->retention);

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
        self::assertSame(Retention::Clear, $settling->active->retention);

        $clear = $ledger->finishSettle($settle, true);
        self::assertInstanceOf(ClearTicket::class, $clear);
        $ledger->finishClear($clear, true);
        self::assertNull($ledger->slot($key));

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
        self::assertSame(Retention::Clear, $settling2->active->retention);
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

        $turn = $this->activate($ledger, $ref, $actor, $states);
        $deact = $ledger->beginDeactivateInstance($actor, new ActorReference('7', 'DeclaredType'));
        self::assertInstanceOf(TurnTicket::class, $deact);
        self::assertSame($key, $deact->key);
        self::assertSame($ref, $deact->reference);
        self::assertTrue($deact->isDeactivationTurn);
        self::assertTrue($ledger->claimDeactivationHook($deact));

        $collision = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $collision);
        self::assertSame($unheld, $collision->actor);
        self::assertFalse($collision->deferredToActivation);
        self::assertSame($ref, $ledger->holderOf($unheld)?->reference);
        self::assertSame(2, $this->holderCount($ledger));
        $this->assertBusy(
            static fn() => $ledger->beginDeactivateInstance($unheld, $ref),
            $ref,
            'R3: second unheld deactivation of a reserved instance on the same key must throw ActorBusy',
        );
        $otherRef = new ActorReference('other', 'AliasType');
        $this->assertBusy(
            static fn() => $ledger->beginDeactivateInstance($unheld, $otherRef),
            $ref,
            'R3: second unheld deactivation of a reserved instance on another key must throw ActorBusy',
        );
        $otherAct = $ledger->admitTurn($otherRef);
        self::assertInstanceOf(ActivationTicket::class, $otherAct);
        self::assertSame(
            $key,
            $ledger->bindInstance($otherAct, $unheld),
            'R3: unheld instance reserved during collision hook cannot be bound to another key',
        );
        self::assertNull($ledger->failActivation($otherAct));

        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deact, TurnExit::Returned));
        $settle = $ledger->leaveTurn($turn, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        $clear = $ledger->finishSettle($settle, true);
        self::assertInstanceOf(ClearTicket::class, $clear);

        $unheld2 = new KeyLedgerTestActor('7', 'DeclaredType');
        $clearCollision = $ledger->beginDeactivateInstance($unheld2, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $clearCollision);
        self::assertFalse($clearCollision->deferredToActivation);
        $ledger->unwind($clearCollision);
        self::assertNull($ledger->holderOf($unheld2));
        $ledger->finishClear($clear, true);
        self::assertNull($ledger->slot($key));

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
        self::assertNull($ledger->holderOf($unheld));
        self::assertSame(0, $this->holderCount($ledger));
        $this->assertIllegal(static fn() => $ledger->finishUnheldCollision($collision));
        $ledger->unwind($collision);

        $evict1 = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(EvictTicket::class, $evict1);
        self::assertSame($ref, $ledger->holderOf($unheld)?->reference);
        $otherAct2 = $ledger->admitTurn($otherRef);
        self::assertInstanceOf(ActivationTicket::class, $otherAct2);
        self::assertSame(
            $key,
            $ledger->bindInstance($otherAct2, $unheld),
            'R3: unheld instance in Evicting cannot be bound to another key',
        );
        self::assertNull($ledger->failActivation($otherAct2));
        $ledger->finishClear($evict1, false);
        self::assertNull($ledger->holderOf($unheld));
        self::assertTrue($ledger->isDirty($key));

        $evict2 = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(EvictTicket::class, $evict2);
        $ledger->finishClear($evict2, true);
        self::assertFalse($ledger->isDirty($key));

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

        $this->assertIllegal(static fn() => $staleLedger->finishUnheldCollision($staleCollision2));
        $staleLedger->unwind($staleCollision2);
        self::assertSame(
            $ref,
            $staleLedger->holderOf($unheld)?->reference,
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
        $staleLedger->finishClear($activeEvict, true);
        self::assertNull($staleLedger->holderOf($unheld));

        $act = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act);
        $actCollision = $ledger->beginDeactivateInstance($unheld, $ref);
        self::assertInstanceOf(UnheldLiveCollision::class, $actCollision);
        self::assertTrue($actCollision->deferredToActivation);
        $ledger->finishUnheldCollision($actCollision);
        $activating = $ledger->slot($key);
        self::assertInstanceOf(Activating::class, $activating);
        self::assertTrue($activating->deferredClear);

        $clearDeferred = $ledger->failActivation($act, $states);
        self::assertInstanceOf(ClearTicket::class, $clearDeferred);
        $ledger->finishClear($clearDeferred, true);
        self::assertNull($ledger->slot($key));
        self::assertFalse($ledger->isDirty($key));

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
        $ledger->unwind($turn3);
    }

    public function testNestedFailureRaisesRetentionToDropAndOuterCommitRespectsT11ThroughT18(): void
    {
        $ledger = new KeyLedger();
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $actor = new KeyLedgerTestActor('1');
        $states = $this->dummyStates();

        $outer = $this->activate($ledger, $ref, $actor, $states);
        $inner = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $inner);

        $rb = $ledger->leaveTurn($inner, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb);
        $rbSlot = $ledger->slot($key);
        self::assertInstanceOf(RollingBackNested::class, $rbSlot);
        self::assertSame(Retention::Drop, $rbSlot->active->retention);

        self::assertNull($ledger->finishNestedRollback($rb, true));
        $activeAfterRb = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $activeAfterRb);
        self::assertSame(Retention::Drop, $activeAfterRb->retention);

        $settle = $ledger->leaveTurn($outer, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertSame(SettleOp::Commit, $settle->op);
        $settling = $ledger->slot($key);
        self::assertInstanceOf(Settling::class, $settling);
        self::assertSame(Retention::Drop, $settling->active->retention);

        self::assertNull($ledger->finishSettle($settle, true));
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->holderOf($actor));
        self::assertFalse($ledger->isDirty($key));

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
        self::assertSame(Retention::Clear, $settling2->active->retention);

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

        $turnKeep = $this->activate($ledger, $ref, $actor, $states);
        $settleKeep = $ledger->leaveTurn($turnKeep, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settleKeep);
        self::assertNull($ledger->finishSettle($settleKeep, false));
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->holderOf($actor));
        self::assertTrue($ledger->isDirty($key));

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

        $act1 = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act1);
        self::assertTrue($act1->clearFirst);
        self::assertTrue($ledger->isDirty($key), 'Dirty flag must stay set until pre-activation clear succeeds');
        self::assertNull($ledger->failActivation($act1));
        self::assertTrue($ledger->isDirty($key));

        $act2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act2);
        self::assertTrue($act2->clearFirst);
        $ledger->markPreActivationCleared($act2);
        self::assertFalse($ledger->isDirty($key));
        self::assertNull($ledger->failActivation($act2));
        self::assertFalse($ledger->isDirty($key));

        $turn2 = $this->activate($ledger, $ref, $actor, $states);
        $settle2 = $ledger->leaveTurn($turn2, TurnExit::Threw);
        self::assertInstanceOf(SettleTicket::class, $settle2);
        $clear2 = $ledger->finishSettle($settle2, false);
        self::assertInstanceOf(ClearTicket::class, $clear2);
        self::assertTrue($ledger->isDirty($key));
        $ledger->finishClear($clear2, true);
        self::assertFalse($ledger->isDirty($key));

        $evict = $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref);
        self::assertInstanceOf(EvictTicket::class, $evict);
        $ledger->finishClear($evict, false);
        self::assertTrue($ledger->isDirty($key));

        $act3 = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $act3);
        self::assertTrue($act3->clearFirst);
        $ledger->markPreActivationCleared($act3);
        $ledger->markStatesResolved($act3);
        self::assertNull($ledger->bindInstance($act3, $actor));
        $clear3 = $ledger->failActivation($act3, $states);
        self::assertInstanceOf(ClearTicket::class, $clear3);
        self::assertSame($key, $ledger->holderOf($actor)?->key);
        $ledger->finishClear($clear3, true);
        self::assertNull($ledger->holderOf($actor));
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

        $this->assertIllegal(static fn() => $ledger->markPreActivationCleared($act));
        $this->assertIllegal(static fn() => $ledger->succeedActivation($act, $actor1, $states));

        self::assertNull($ledger->bindInstance($act, $actor1));
        $this->assertIllegal(static fn() => $ledger->bindInstance($act, $actor2));
        $this->assertIllegal(static fn() => $ledger->succeedActivation($act, $actor2, $states));

        $turn1 = $ledger->succeedActivation($act, $actor1, $states);
        $this->assertIllegal(static fn() => $ledger->markStatesResolved($act));
        $this->assertIllegal(static fn() => $ledger->bindInstance($act, $actor2));
        $this->assertIllegal(static fn() => $ledger->succeedActivation($act, $actor1, $states));
        $this->assertIllegal(static fn() => $ledger->failActivation($act));

        $turn2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn2);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($turn2, TurnExit::Returned));
        $this->assertIllegal(static fn() => $ledger->leaveTurn($turn2, TurnExit::Returned));
        $this->assertIllegal(static fn() => $ledger->claimDeactivationHook($turn2));

        $settle1 = $ledger->leaveTurn($turn1, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle1);
        self::assertNull($ledger->finishSettle($settle1, true));
        $this->assertIllegal(static fn() => $ledger->finishSettle($settle1, true));

        $turn5 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $turn5);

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
            'Stale nested rollback ticket from earlier step must be rejected',
        );
        self::assertNull($ledger->finishNestedRollback($rb2, true));

        $settle2 = $ledger->leaveTurn($turn5, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle2);
        $this->assertIllegal(
            static fn() => $ledger->finishSettle($settle1, true),
            'Stale settle ticket from earlier turn must be rejected',
        );
        self::assertNull($ledger->finishSettle($settle2, true));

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
        $ledger->finishClear($evict, true);
        $this->assertIllegal(static fn() => $ledger->finishClear($evict, true));

        $evictFail = $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref);
        self::assertInstanceOf(EvictTicket::class, $evictFail);
        $ledger->finishClear($evictFail, false);

        $dirtyAct = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $dirtyAct);
        self::assertTrue($dirtyAct->clearFirst);
        self::assertNull($ledger->bindInstance($dirtyAct, $actor1));
        $this->assertIllegal(static fn() => $ledger->succeedActivation($dirtyAct, $actor1, $states));
        $ledger->markPreActivationCleared($dirtyAct);
        $this->assertIllegal(static fn() => $ledger->markPreActivationCleared($dirtyAct));
        $ledger->unwind($dirtyAct);
    }

    public function testAllUnwindTransitionsCleanUpAndAreIdempotent(): void
    {
        $ref = new ActorReference('1', 'LedgerActor');
        $key = KeyLedger::keyOf($ref);
        $states = $this->dummyStates();

        $ledger = new KeyLedger();
        $actClean = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $actClean);
        $ledger->unwind($actClean);
        self::assertNull($ledger->slot($key));
        self::assertFalse($ledger->isDirty($key));
        $ledger->unwind($actClean);

        $actor = new KeyLedgerTestActor('1');
        $actBound = $ledger->admitTurn($ref);
        self::assertInstanceOf(ActivationTicket::class, $actBound);
        self::assertNull($ledger->bindInstance($actBound, $actor));
        $ledger->unwind($actBound);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->holderOf($actor));
        self::assertTrue($ledger->isDirty($key));

        $ledger = new KeyLedger();
        $soleTurn = $this->activate($ledger, $ref, $actor, $states);
        $ledger->unwind($soleTurn);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->holderOf($actor));
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwind($soleTurn);

        $ledger = new KeyLedger();
        $outer = $this->activate($ledger, $ref, $actor, $states);
        $inner = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $inner);
        $ledger->unwind($inner);
        $slot = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $slot);
        self::assertCount(1, $slot->openTurns);
        self::assertSame(Retention::Poison, $slot->retention);
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwind($inner);
        $slotAgain = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $slotAgain);
        self::assertCount(1, $slotAgain->openTurns);

        $ledger = new KeyLedger();
        $t1 = $this->activate($ledger, $ref, $actor, $states);
        $t2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $t2);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($t2, TurnExit::Returned));
        $ledger->unwind($t2);
        $activeAfter = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $activeAfter);
        self::assertCount(1, $activeAfter->openTurns);
        self::assertSame(Retention::Keep, $activeAfter->retention);
        self::assertFalse($ledger->isDirty($key));

        $t3 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $t3);
        $rb1 = $ledger->leaveTurn($t3, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb1);
        $ledger->unwind($rb1);
        $afterRbUnwind = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $afterRbUnwind);
        self::assertCount(1, $afterRbUnwind->openTurns);
        self::assertSame(Retention::Poison, $afterRbUnwind->retention);
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwind($rb1);

        $ledger = new KeyLedger();
        $outer2 = $this->activate($ledger, $ref, $actor, $states);
        $inner2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $inner2);
        $rb2 = $ledger->leaveTurn($inner2, TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rb2);
        $ledger->unwind($outer2);
        $rbSlot = $ledger->slot($key);
        self::assertInstanceOf(RollingBackNested::class, $rbSlot);
        self::assertCount(0, $rbSlot->active->openTurns);
        self::assertSame($key, $ledger->holderOf($actor)?->key);
        $ledger->unwind($rb2);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->holderOf($actor));
        self::assertTrue($ledger->isDirty($key));

        $ledger = new KeyLedger();
        $stTurn1 = $this->activate($ledger, $ref, $actor, $states);
        $settle1 = $ledger->leaveTurn($stTurn1, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle1);
        self::assertNull($ledger->finishSettle($settle1, true));
        $stTurn2 = $ledger->admitTurn($ref);
        self::assertInstanceOf(TurnTicket::class, $stTurn2);
        $settle2 = $ledger->leaveTurn($stTurn2, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle2);
        $ledger->unwind($settle1);
        self::assertInstanceOf(Settling::class, $ledger->slot($key));
        self::assertFalse($ledger->isDirty($key));
        $ledger->unwind($settle2);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->holderOf($actor));
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwind($settle2);

        $ledger = new KeyLedger();
        $cTurn = $this->activate($ledger, $ref, $actor, $states);
        $cDeact = $ledger->beginDeactivateInstance($actor, $ref);
        self::assertInstanceOf(TurnTicket::class, $cDeact);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($cDeact, TurnExit::Returned));
        $cSettle = $ledger->leaveTurn($cTurn, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $cSettle);
        $clearTicket = $ledger->finishSettle($cSettle, true);
        self::assertInstanceOf(ClearTicket::class, $clearTicket);
        $ledger->unwind($clearTicket);
        self::assertNull($ledger->slot($key));
        self::assertNull($ledger->holderOf($actor));
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwind($clearTicket);

        $ledger = new KeyLedger();
        $evictTicket = $ledger->beginDeactivateInstance(new KeyLedgerTestActor('1'), $ref);
        self::assertInstanceOf(EvictTicket::class, $evictTicket);
        $ledger->unwind($evictTicket);
        self::assertNull($ledger->slot($key));
        self::assertTrue($ledger->isDirty($key));
        $ledger->unwind($evictTicket);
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
}
