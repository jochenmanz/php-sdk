<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Settlement operation executed exclusively after the outermost turn exits.
 *
 * @internal
 */
enum SettleOp
{
    case Commit;
    case RollBack;
}
