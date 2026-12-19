<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Where a {@see CallbackLoan} stands, unless the base runtime refused it or failed lookup/activation, which the loan
 * records as that exception.
 *
 * @internal
 */
enum LoanPhase
{
    /** Not run, and not failed before admission. */
    case Waiting;

    /** Run, so any `ActorBusy` or `NotFound` that follows is not the callback's own. */
    case Invoked;
}
