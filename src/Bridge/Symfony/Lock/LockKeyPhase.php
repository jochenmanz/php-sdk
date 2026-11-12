<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock;

/**
 * Where a Symfony lock `Key` stands with `DaprLockStore`: never saved, holding an ownership token without the lock, or
 * holding the lock. A released key keeps its token, so it is `Tokened` again.
 *
 * @internal
 */
enum LockKeyPhase
{
    case Fresh;
    case Tokened;
    case Acquired;
}
