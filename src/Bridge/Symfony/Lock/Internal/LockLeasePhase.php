<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock\Internal;

/** @internal */
enum LockLeasePhase
{
    /** Asked for, but not answered: the sidecar may have granted it. */
    case AcquisitionUncertain;
    case Acquired;
    case ReleaseUncertain;
}
