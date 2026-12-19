<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * @internal
 */
enum TurnExit
{
    case Returned;
    case Threw;
}
