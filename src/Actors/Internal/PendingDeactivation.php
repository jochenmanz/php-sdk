<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * One deactivation that runs `onDeactivation()` outside a turn, from when it began until it ended. The hook can wait on
 * a Fiber, and so can the cleanup of another operation on the same key. When any operation clears the key's cache
 * meanwhile, it marks every pending deactivation of the key, and a marked one leaves the key alone when its hook
 * returned: the cache it was to clear is gone, and what the key holds by then belongs to a later activation.
 *
 * The runtime keeps these only while their deactivations run, so nothing accumulates per key.
 *
 * @internal
 */
final class PendingDeactivation
{
    public private(set) bool $cacheCleared = false;

    public function markCacheCleared(): void
    {
        $this->cacheCleared = true;
    }
}
