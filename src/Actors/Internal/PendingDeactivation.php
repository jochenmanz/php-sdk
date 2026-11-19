<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Exceptions\IllegalStateTransition;

/**
 * One deactivation that runs `onDeactivation()` outside a turn, from when it began until it ended. The hook can wait on
 * a Fiber, and so can the cleanup of another operation on the same key. Any operation that clears the key's cache
 * meanwhile claims that clearing for every pending deactivation of the key first. A claimed one leaves the key alone
 * when its hook returned: the cache it was to clear is gone, or the operation that failed to clear it reports that, and
 * what the key holds by then belongs to a later activation.
 *
 * The runtime keeps these only while their deactivations run, so nothing accumulates per key.
 *
 * @internal
 */
final class PendingDeactivation
{
    public private(set) PendingClearing $clearing = PendingClearing::Unclaimed;

    /**
     * Another operation clears the key's cache, before it tries to: the claim stands whether that clearing succeeds,
     * waits or fails.
     *
     * @throws IllegalStateTransition Once the deactivation completed: it is no longer pending
     */
    public function claim(): void
    {
        if ($this->clearing === PendingClearing::Completed) {
            throw IllegalStateTransition::of($this, $this->clearing, 'claim');
        }

        $this->clearing = PendingClearing::Claimed;
    }

    /** @throws IllegalStateTransition When it completed already */
    public function complete(): void
    {
        if ($this->clearing === PendingClearing::Completed) {
            throw IllegalStateTransition::of($this, $this->clearing, 'complete');
        }

        $this->clearing = PendingClearing::Completed;
    }
}
