<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Internal\KeyLedger;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Tests\Fixtures\KeyLedger\KeyLedgerTestState;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

abstract class KeyLedgerTestCase extends TestCase
{
    protected function slotCount(KeyLedger $ledger): int
    {
        return count(new ReflectionProperty($ledger, 'slots')->getValue($ledger));
    }

    /** The number of instances in use, those that are deactivated without an activation included. */
    protected function holderCount(KeyLedger $ledger): int
    {
        return count(new ReflectionProperty($ledger, 'holders')->getValue($ledger));
    }

    /** @return array<string, ActorState> */
    protected function dummyStates(): array
    {
        return ['state' => new ReflectionClass(KeyLedgerTestState::class)->newInstanceWithoutConstructor()];
    }

    /** @param callable(): mixed $fn */
    protected function assertBusy(callable $fn, ActorReference $expectedReference): void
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
    protected function assertIllegal(callable $fn, string $message = 'Expected IllegalStateTransition to be thrown'): void
    {
        try {
            $fn();
            self::fail($message);
        } catch (IllegalStateTransition) {
            $this->addToAssertionCount(1);
        }
    }
}
