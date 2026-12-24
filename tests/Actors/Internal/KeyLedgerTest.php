<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActivationTicket;
use Dapr\Actors\Internal\EvictTicket;
use Dapr\Actors\Internal\KeyLedger;
use Dapr\Actors\Internal\NestedRollbackTicket;
use Dapr\Actors\Internal\PoisonedTurn;
use Dapr\Actors\Internal\Retention;
use Dapr\Actors\Internal\SettleTicket;
use Dapr\Actors\Internal\SharedTurn;
use Dapr\Actors\Internal\TurnExit;
use Dapr\Actors\Internal\TurnTicket;
use Dapr\Actors\Internal\UnheldLiveCollision;
use Dapr\Tests\Fixtures\KeyLedger\KeyLedgerTestActor;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;

/** What becomes of an activation. {@see KeyLedgerModelTest} checks the rules that hold for every sequence of steps. */
final class KeyLedgerTest extends KeyLedgerTestCase
{
    private ActorReference $reference;

    private string $key;

    private Actor $actor;

    #[\Override]
    protected function setUp(): void
    {
        $this->reference = new ActorReference('1', 'LedgerActor');
        $this->key = KeyLedger::keyOf($this->reference);
        $this->actor = new KeyLedgerTestActor('1');
    }

    public function testKeysOfDifferentActorsDiffer(): void
    {
        self::assertNotSame(
            KeyLedger::keyOf(new ActorReference('c', 'a/b')),
            KeyLedger::keyOf(new ActorReference('b/c', 'a')),
        );

        $this->expectException(JsonException::class);
        KeyLedger::keyOf(new ActorReference("\xFF", 'Alpha'));
    }

    /** @return iterable<string, array{Retention, bool}> */
    public static function retentions(): iterable
    {
        yield 'kept in memory' => [Retention::Keep, true];
        yield 'dropped after each call' => [Retention::Drop, false];
    }

    #[DataProvider('retentions')]
    public function testACommittedActivationServesTheNextTurnOnlyIfItIsKept(Retention $afterTurn, bool $isKept): void
    {
        $ledger = new KeyLedger($afterTurn);
        $this->commit($ledger, $this->activate($ledger));

        self::assertSame($isKept, $ledger->admitTurn($this->reference) instanceof TurnTicket);
        self::assertSame($isKept, $ledger->holderOf($this->actor) !== null);
    }

    public function testAFailedTurnDropsItsActivation(): void
    {
        $ledger = new KeyLedger();

        self::assertInstanceOf(PoisonedTurn::class, $ledger->leaveTurn($this->activate($ledger), TurnExit::Threw));
        $this->assertForgotten($ledger);
    }

    public function testAfterAFailedNestedTurnTheOutermostOneCommitsAndDropsTheActivation(): void
    {
        $ledger = new KeyLedger();
        $outer = $this->activate($ledger);
        $ledger->finishNestedRollback($this->failNested($ledger), true);

        $this->commit($ledger, $outer);
        $this->assertForgotten($ledger);
    }

    public function testAFailedNestedRollbackFailsAllEnclosingTurns(): void
    {
        $ledger = new KeyLedger();
        $outer = $this->activate($ledger);
        $middle = $this->nest($ledger);
        $ledger->finishNestedRollback($this->failNested($ledger), false);

        self::assertInstanceOf(PoisonedTurn::class, $ledger->leaveTurn($middle, TurnExit::Returned));
        self::assertInstanceOf(PoisonedTurn::class, $ledger->leaveTurn($outer, TurnExit::Returned));
        $this->assertForgotten($ledger);
    }

    public function testATurnThatEndsDuringANestedRollbackFails(): void
    {
        $ledger = new KeyLedger();
        $outer = $this->activate($ledger);
        $rollback = $this->failNested($ledger);

        self::assertInstanceOf(PoisonedTurn::class, $ledger->leaveTurn($outer, TurnExit::Returned));
        $this->assertBusy(fn() => $ledger->admitTurn($this->reference), $this->reference);
        $ledger->finishNestedRollback($rollback, true);
        $this->assertForgotten($ledger);
    }

    public function testAnAbandonedNestedTurnFailsTheEnclosingOne(): void
    {
        $ledger = new KeyLedger();
        $outer = $this->activate($ledger);
        $ledger->unwind($this->nest($ledger));

        self::assertInstanceOf(PoisonedTurn::class, $ledger->leaveTurn($outer, TurnExit::Returned));
        $this->assertForgotten($ledger);
    }

    public function testADeactivationRunsItsHookOnceAndDropsTheActivationAfterTheOutermostTurn(): void
    {
        $ledger = new KeyLedger();
        $outer = $this->activate($ledger);
        // The actor may give itself another ID or type than the sidecar uses.
        $declared = new ActorReference('01', 'DeclaredType');
        $claims = [];
        foreach (['first', 'second'] as $_) {
            $deactivation = $ledger->beginDeactivateInstance($this->actor, $declared);
            self::assertInstanceOf(TurnTicket::class, $deactivation);
            self::assertSame($this->reference, $deactivation->reference);
            $claims[] = $ledger->claimDeactivationHook($deactivation);
            self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($deactivation, TurnExit::Returned));
        }

        self::assertSame([true, false], $claims);
        $this->commit($ledger, $outer);
        $this->assertForgotten($ledger);
    }

    public function testAnInstanceIsReservedWhileItIsDeactivatedWithoutAnActivation(): void
    {
        $ledger = new KeyLedger();
        $live = $this->activate($ledger);
        $stranger = new KeyLedgerTestActor('1');
        $collision = $ledger->beginDeactivateInstance($stranger, $this->reference);
        self::assertInstanceOf(UnheldLiveCollision::class, $collision);
        $ledger->leaveTurn($live, TurnExit::Threw);
        $this->assertReserved($ledger, $stranger);
        $ledger->unwind($collision);

        $eviction = $ledger->beginDeactivateInstance($stranger, $this->reference);
        self::assertInstanceOf(EvictTicket::class, $eviction);
        $ledger->unwind($collision); // stale
        $this->assertReserved($ledger, $stranger);
        $ledger->unwind($eviction);

        self::assertNull($ledger->holderOf($stranger));
        self::assertNull($ledger->slot($this->key));
    }

    private function assertReserved(KeyLedger $ledger, Actor $instance): void
    {
        $other = new ActorReference('other', 'LedgerActor');
        $this->assertBusy(static fn() => $ledger->beginDeactivateInstance($instance, $other), $this->reference);
        $activation = $ledger->admitTurn($other);
        self::assertInstanceOf(ActivationTicket::class, $activation);
        self::assertSame($this->key, $ledger->bindInstance($activation, $instance));
        $ledger->unwind($activation);
    }

    private function assertForgotten(KeyLedger $ledger): void
    {
        self::assertNull($ledger->slot($this->key));
        self::assertNull($ledger->holderOf($this->actor));
    }

    private function activate(KeyLedger $ledger): TurnTicket
    {
        $ticket = $ledger->admitTurn($this->reference);
        self::assertInstanceOf(ActivationTicket::class, $ticket);
        self::assertNull($ledger->bindInstance($ticket, $this->actor));

        return $ledger->succeedActivation($ticket, $this->actor, $this->dummyStates());
    }

    private function commit(KeyLedger $ledger, TurnTicket $outermost): void
    {
        $settle = $ledger->leaveTurn($outermost, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        $ledger->finishSettle($settle);
    }

    private function nest(KeyLedger $ledger): TurnTicket
    {
        $nested = $ledger->admitTurn($this->reference);
        self::assertInstanceOf(TurnTicket::class, $nested);

        return $nested;
    }

    private function failNested(KeyLedger $ledger): NestedRollbackTicket
    {
        $rollback = $ledger->leaveTurn($this->nest($ledger), TurnExit::Threw);
        self::assertInstanceOf(NestedRollbackTicket::class, $rollback);

        return $rollback;
    }
}
