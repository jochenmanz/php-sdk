<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock\Internal;

/** @internal */
enum LockLeasePhase
{
    case Acquired;
    case ReleaseUncertain;
}
