<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActivationReservation;
use Dapr\Actors\Internal\CallbackLoan;
use Dapr\Actors\Internal\PendingClearing;
use Dapr\Actors\Internal\PendingDeactivation;
use Dapr\Actors\Internal\ReservedCache;
use Dapr\Actors\Internal\ReservedInstance;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\IllegalStateTransition;
use PHPUnit\Framework\TestCase;

final class RecordsTestActor extends AbstractActor
{
    #[\Override]
    public function getType(): string
    {
        return 'RecordsTest';
    }
}

/**
 * 011-R27 (fresh round 2). The ownership records of `ActorRuntime` keep their state as enums or exact variants and
 * refuse transitions that would mean the runtime lost track of one.
 */
final class ActorRuntimeRecordsTest extends TestCase
{
    public function testAReservationHoldsOneInstanceAndRemembersADeferredClearing(): void
    {
        $reservation = new ActivationReservation(new ActorReference('1', 'RecordsTest'));
        self::assertSame(ReservedInstance::Building, $reservation->instance);
        self::assertSame(ReservedCache::Kept, $reservation->cache);

        $actor = new RecordsTestActor('1');
        $reservation->deferEviction();
        $reservation->hold($actor);
        $reservation->deferEviction();

        self::assertSame($actor, $reservation->instance);
        self::assertSame(ReservedCache::ClearedIfActivationFails, $reservation->cache);
        $this->expectException(IllegalStateTransition::class);
        $reservation->hold(new RecordsTestActor('1'));
    }

    /** A claim stands however the clearing ends, and a completed deactivation can no longer be claimed. */
    public function testAPendingDeactivationStaysClaimedUntilItCompletes(): void
    {
        $pending = new PendingDeactivation();
        self::assertSame(PendingClearing::Unclaimed, $pending->clearing);

        $pending->claim();
        $pending->claim();
        self::assertSame(PendingClearing::Claimed, $pending->clearing);
        $pending->complete();
        self::assertSame(PendingClearing::Completed, $pending->clearing);

        foreach ([$pending->claim(...), $pending->complete(...)] as $transition) {
            try {
                $transition();
                self::fail('a completed deactivation accepted a transition');
            } catch (IllegalStateTransition) {
                self::assertSame(PendingClearing::Completed, $pending->clearing);
            }
        }
    }

    /**
     * Only the exact `ActorBusy` with which the base refused the callback's own reference object, before the loan ran,
     * is its refusal: not an equal exception, not a refusal for another reference, and not one after the loan ran.
     */
    public function testACallbackLoanRecognizesOnlyTheRefusalOfItsOwnReferenceBeforeItRan(): void
    {
        $reference = new ActorReference('1', 'RecordsTest');
        $loan = new CallbackLoan($reference, static fn() => null);
        $refusal = new ActorBusy($reference);

        $otherReference = new ActorReference('1', 'RecordsTest');
        $otherRefusal = new ActorBusy($otherReference);
        $loan->refuse($otherReference, $otherRefusal);
        self::assertFalse($loan->wasRefusedWith($otherRefusal), 'the refusal came from a different reference object');

        $loan->refuse($reference, $refusal);
        self::assertTrue($loan->wasRefusedWith($refusal));
        self::assertFalse($loan->wasRefusedWith(new ActorBusy($reference)), 'an equal exception is another one');

        $loan(new RecordsTestActor('1'));
        self::assertFalse($loan->wasRefusedWith($refusal), 'an override retried, and the loan ran');
        $loan->refuse($reference, $refusal);
        self::assertFalse($loan->wasRefusedWith($refusal), 'refused after it ran');
    }
}
