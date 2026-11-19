<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;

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
    public private(set) ?Actor $actor = null;

    public private(set) bool $evictionDeferred = false;

    public function __construct(
        public readonly ActorReference $reference,
    ) {}

    public function hold(Actor $actor): void
    {
        $this->actor = $actor;
    }

    public function deferEviction(): void
    {
        $this->evictionDeferred = true;
    }
}
