<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActivationTicket;
use Dapr\Actors\Internal\Active;
use Dapr\Actors\Internal\KeyLedger;
use Dapr\Actors\Internal\SettleOp;
use Dapr\Actors\Internal\SettleTicket;
use Dapr\Actors\Internal\Settling;
use Dapr\Actors\Internal\SharedTurn;
use Dapr\Actors\Internal\TurnExit;
use Dapr\Actors\Internal\TurnTicket;
use Dapr\Exceptions\IllegalStateTransition;
use PHPUnit\Framework\TestCase;

final class ActivationTestActor extends AbstractActor
{
    #[\Override]
    public function getType(): string
    {
        return 'ActivationTest';
    }
}

/**
 * The ledger counts open turns per activation generation, and only the outermost turn settles. A turn ticket that has
 * already left is refused without altering the count or phase, so the next real turn is still the outermost one.
 */
final class ActorActivationTest extends TestCase
{
    public function testLeavingWithAClosedTurnTicketWhenIdleIsRefusedAndKeepsTheCount(): void
    {
        [$ledger, $reference, $firstTurn] = $this->activatedLedger();
        $key = KeyLedger::keyOf($reference);

        $settle = $ledger->leaveTurn($firstTurn, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle);
        self::assertNull($ledger->finishSettle($settle, true));

        $this->assertLeaveIsRefused($ledger, $firstTurn);

        $slot = $ledger->slot($key);
        self::assertInstanceOf(Active::class, $slot);
        self::assertSame(0, $slot->turns);

        $nextTurn = $ledger->admitTurn($reference);
        self::assertInstanceOf(TurnTicket::class, $nextTurn);
        $nextSettle = $ledger->leaveTurn($nextTurn, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $nextSettle, 'the turn that entered is still the outermost one');
        self::assertSame(SettleOp::Commit, $nextSettle->op);
        self::assertInstanceOf(Settling::class, $ledger->slot($key));
    }

    public function testLeavingAgainAfterTheOutermostTurnLeftIsRefusedAndKeepsTheCount(): void
    {
        [$ledger, $reference, $outer] = $this->activatedLedger();
        $key = KeyLedger::keyOf($reference);

        $inner = $ledger->admitTurn($reference);
        self::assertInstanceOf(TurnTicket::class, $inner);
        self::assertInstanceOf(SharedTurn::class, $ledger->leaveTurn($inner, TurnExit::Returned), 'a nested turn left');

        $settle = $ledger->leaveTurn($outer, TurnExit::Returned);
        self::assertInstanceOf(SettleTicket::class, $settle, 'the outermost turn left');

        $this->assertLeaveIsRefused($ledger, $outer);

        self::assertInstanceOf(Settling::class, $ledger->slot($key));
        self::assertNull($ledger->finishSettle($settle, true));

        $nextTurn = $ledger->admitTurn($reference);
        self::assertInstanceOf(TurnTicket::class, $nextTurn);
        self::assertInstanceOf(
            SettleTicket::class,
            $ledger->leaveTurn($nextTurn, TurnExit::Returned),
            'the next turn is the outermost one',
        );
    }

    /**
     * @return array{KeyLedger, ActorReference, TurnTicket}
     */
    private function activatedLedger(): array
    {
        $ledger = new KeyLedger();
        $reference = new ActorReference('1', 'ActivationTest');
        $actor = new ActivationTestActor('1');

        $activation = $ledger->admitTurn($reference);
        self::assertInstanceOf(ActivationTicket::class, $activation);
        self::assertNull($ledger->bindInstance($activation, $actor));
        $turn = $ledger->succeedActivation($activation, $actor, []);

        return [$ledger, $reference, $turn];
    }

    private function assertLeaveIsRefused(KeyLedger $ledger, TurnTicket $ticket): void
    {
        try {
            $ledger->leaveTurn($ticket, TurnExit::Returned);
        } catch (IllegalStateTransition) {
            return;
        }

        self::fail('leaveTurn() was accepted for a closed turn ticket');
    }
}
