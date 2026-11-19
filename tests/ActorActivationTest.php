<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActivationPhase;
use Dapr\Actors\Internal\ActorActivation;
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
 * 011-R20 (fresh round 1). The activation counts the turns on it, and only the outermost one commits. A turn that leaves
 * without having entered is the runtime's misuse: it is refused before the count changes, so the next real turn is still
 * the outermost one.
 */
final class ActorActivationTest extends TestCase
{
    public function testLeavingWhenNoTurnRunsIsRefusedAndKeepsTheCount(): void
    {
        $activation = $this->activation();

        $this->assertLeaveIsRefused($activation);

        self::assertSame(ActivationPhase::Idle, $activation->phase);
        $activation->enterTurn();
        self::assertTrue($activation->leaveTurn(), 'the turn that entered is still the outermost one');
        self::assertSame(ActivationPhase::Committing, $activation->phase);
    }

    public function testLeavingAgainAfterTheOutermostTurnLeftIsRefusedAndKeepsTheCount(): void
    {
        $activation = $this->activation();
        $activation->enterTurn();
        $activation->enterTurn();
        self::assertFalse($activation->leaveTurn(), 'a nested turn left');
        self::assertTrue($activation->leaveTurn(), 'the outermost turn left');

        $this->assertLeaveIsRefused($activation);

        self::assertSame(ActivationPhase::Committing, $activation->phase);
        $activation->settle();
        $activation->enterTurn();
        self::assertTrue($activation->leaveTurn(), 'the next turn is the outermost one');
    }

    private function activation(): ActorActivation
    {
        return new ActorActivation(new ActivationTestActor('1'), new ActorReference('1', 'ActivationTest'), []);
    }

    private function assertLeaveIsRefused(ActorActivation $activation): void
    {
        try {
            $activation->leaveTurn();
        } catch (IllegalStateTransition) {
            return;
        }

        self::fail('leaveTurn() was accepted while no turn runs');
    }
}
