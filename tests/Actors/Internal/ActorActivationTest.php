<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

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
        self::assertTrue($slot->isIdle());

        $nextTurn = $ledger->admitTurn($reference);
        self::assertInstanceOf(TurnTicket::class, $nextTurn);
        $nextSettle = $ledger->leaveTurn($nextTurn, TurnExit::Returned);
        self::assertInstanceOf(
            SettleTicket::class,
            $nextSettle,
            'The newly admitted turn should still be the outermost turn',
        );
        self::assertSame(SettleOp::Commit, $nextSettle->op);
        self::assertInstanceOf(Settling::class, $ledger->slot($key));
    }

    public function testLeavingAgainAfterTheOutermostTurnLeftIsRefusedAndKeepsTheCount(): void
    {
        [$ledger, $reference, $outer] = $this->activatedLedger();
        $key = KeyLedger::keyOf($reference);

        $inner = $ledger->admitTurn($reference);
        self::assertInstanceOf(TurnTicket::class, $inner);
        self::assertInstanceOf(
            SharedTurn::class,
            $ledger->leaveTurn($inner, TurnExit::Returned),
            'The nested turn should return SharedTurn',
        );

        $settle = $ledger->leaveTurn($outer, TurnExit::Returned);
        self::assertInstanceOf(
            SettleTicket::class,
            $settle,
            'The outermost turn should return SettleTicket',
        );

        $this->assertLeaveIsRefused($ledger, $outer);

        self::assertInstanceOf(Settling::class, $ledger->slot($key));
        self::assertNull($ledger->finishSettle($settle, true));

        $nextTurn = $ledger->admitTurn($reference);
        self::assertInstanceOf(TurnTicket::class, $nextTurn);
        self::assertInstanceOf(
            SettleTicket::class,
            $ledger->leaveTurn($nextTurn, TurnExit::Returned),
            'The next turn should be the outermost turn',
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
