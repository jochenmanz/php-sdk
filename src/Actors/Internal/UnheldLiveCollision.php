<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;

/**
 * Result of `KeyLedger::beginDeactivateInstance()` when an unheld actor instance targets a key that another activation
 * occupies: reserves the unheld instance while `onDeactivation()` runs, without touching the live slot.
 *
 * @internal
 */
final readonly class UnheldLiveCollision
{
    public function __construct(
        public string $key,
        public ActorReference $reference,
        public Actor $actor,
        public bool $deferredToActivation,
    ) {}
}
