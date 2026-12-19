<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * @internal
 */
enum SettleOp
{
    case Commit;
    case RollBack;
}
