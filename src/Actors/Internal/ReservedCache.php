<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * What happens to the cache of a key that an {@see ActivationReservation} holds once the activation ended.
 *
 * @internal
 */
enum ReservedCache
{
    /** Nothing to do: no deactivation of the key ended while it was reserved. */
    case Kept;

    /**
     * A deactivation of the key ended while it was reserved and left its clearing to the activation. A successful
     * activation keeps the cache, as any activation started during that deactivation's hook does. A failed one clears it
     * once, before it releases the key.
     */
    case ClearedIfActivationFails;
}
