<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Who clears the key's cache for a {@see PendingDeactivation}.
 *
 * @internal
 */
enum PendingClearing
{
    /** Its hook runs, and nothing cleared the key's cache since it began: the deactivation decides when it ends. */
    case Unclaimed;

    /** Another operation claimed the clearing since the hook began. The deactivation leaves the key alone. */
    case Claimed;

    /** The deactivation ended and is no longer pending. */
    case Completed;
}
