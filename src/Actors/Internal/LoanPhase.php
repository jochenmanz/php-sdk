<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Tracks whether a {@see CallbackLoan} has started executing (unless rejected during admission/lookup, in which case
 * the loan stores the thrown exception instead).
 *
 * @internal
 */
enum LoanPhase
{
    case Waiting;

    /** Loan has started; any subsequent `ActorBusy` or `NotFound` belongs to user code, not admission. */
    case Invoked;
}
