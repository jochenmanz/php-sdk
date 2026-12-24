<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\CallbackLoan;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Tests\Fixtures\KeyLedger\KeyLedgerTestActor;

final class CallbackLoanTest extends KeyLedgerTestCase
{
    public function testCallbackLoanRecognizesOnlyTheRefusalOfItsOwnReferenceBeforeItRan(): void
    {
        $reference = new ActorReference('1', 'LedgerActor');
        $loan = new CallbackLoan($reference, static fn() => null);
        $refusal = new ActorBusy($reference);

        $otherReference = new ActorReference('1', 'LedgerActor');
        $otherRefusal = new ActorBusy($otherReference);
        $loan->refuse($otherReference, $otherRefusal);
        self::assertFalse($loan->wasRefusedWith($otherRefusal), 'Refusal came from a different reference object');

        $loan->refuse($reference, $refusal);
        self::assertTrue($loan->wasRefusedWith($refusal));
        self::assertFalse($loan->wasRefusedWith(new ActorBusy($reference)), 'Equal exception instance is distinct');

        $loan(new KeyLedgerTestActor('1'));
        self::assertFalse($loan->wasRefusedWith($refusal), 'Override retried and ran the loan');
        $loan->refuse($reference, $refusal);
        self::assertFalse($loan->wasRefusedWith($refusal), 'Refused after execution');
    }

    public function testCallbackLoanRecognizesOnlyTheNotFoundOfItsOwnReferenceBeforeItRan(): void
    {
        $reference = new ActorReference('1', 'LedgerActor');
        $loan = new CallbackLoan($reference, static fn() => null);
        $notFound = new NotFound('actor not found');

        $otherReference = new ActorReference('1', 'LedgerActor');
        $otherNotFound = new NotFound('actor not found');
        $loan->notFound($otherReference, $otherNotFound);
        self::assertFalse($loan->wasNotFoundWith($otherNotFound), 'Failure came from a different reference object');

        $loan->notFound($reference, $notFound);
        self::assertTrue($loan->wasNotFoundWith($notFound));
        self::assertFalse($loan->wasNotFoundWith(new NotFound('actor not found')), 'Equal exception instance is distinct');

        $laterNotFound = new NotFound('second failure');
        $loan->notFound($reference, $laterNotFound);
        self::assertFalse($loan->wasNotFoundWith($notFound), 'Later failure replaces the earlier one');
        self::assertTrue($loan->wasNotFoundWith($laterNotFound));

        $loan(new KeyLedgerTestActor('1'));
        self::assertFalse($loan->wasNotFoundWith($laterNotFound), 'Override retried and ran the loan');
        $loan->notFound($reference, $notFound);
        self::assertFalse($loan->wasNotFoundWith($notFound), 'Failed after execution');
    }
}
