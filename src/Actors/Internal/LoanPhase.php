<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Where a {@see CallbackLoan} stands, unless the base runtime refused it, which the loan records as that exception.
 *
 * @internal
 */
enum LoanPhase
{
    /** Not run, and not refused. */
    case Waiting;

    /** Run, so any refusal that follows is not the callback's own. */
    case Invoked;
}
