<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Exceptions\IllegalStateTransition;

/**
 * A key whose actor the runtime builds and activates. The factory, the cache and `onActivation()` can wait on a Fiber,
 * so the key refuses turns and deactivations until the activation succeeded or failed.
 *
 * Once the factory produced the instance, the reservation holds it: a deactivation of that instance then finds the key
 * it is being activated under, before any turn ran on it. A deactivation of an instance this runtime does not hold that
 * ends while the key is reserved defers its cache clearing to the reservation: a failed activation clears the key's
 * cache, a successful one keeps it, as for any activation started while that deactivation ran.
 *
 * @internal
 */
final class ActivationReservation
{
    /** The instance being activated, once the factory produced it. */
    public private(set) Actor|ReservedInstance $instance = ReservedInstance::Building;

    public private(set) ReservedCache $cache = ReservedCache::Kept;

    public function __construct(
        public readonly ActorReference $reference,
    ) {}

    /** @throws IllegalStateTransition Once it holds an instance */
    public function hold(Actor $actor): void
    {
        if ($this->instance !== ReservedInstance::Building) {
            throw IllegalStateTransition::of($this, 'holding an instance', 'hold');
        }

        $this->instance = $actor;
    }

    /** A deactivation of the key ended while it is reserved. Several may. */
    public function deferEviction(): void
    {
        $this->cache = ReservedCache::ClearedIfActivationFails;
    }
}
