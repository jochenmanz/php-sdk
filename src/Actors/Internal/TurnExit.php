<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * How a turn's body completed before leaving the ledger.
 *
 * @internal
 */
enum TurnExit
{
    case Returned;
    case Threw;
}
