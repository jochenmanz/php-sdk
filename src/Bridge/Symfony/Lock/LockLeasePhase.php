<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock;

/** @internal */
enum LockLeasePhase
{
    case Acquired;
    case ReleaseUncertain;
}
