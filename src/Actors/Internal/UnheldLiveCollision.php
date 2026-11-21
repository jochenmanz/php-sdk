<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;

/**
 * Result of `KeyLedger::beginDeactivateInstance()` when an unheld actor instance targets a key currently held by a
 * live slot (D4 / 011-R1): reserves the unheld instance while `onDeactivation()` runs without touching the live slot.
 *
 * @internal
 */
final readonly class UnheldLiveCollision
{
    public function __construct(
        public Actor $actor,
        public ActorReference $reference,
        public bool $deferredToActivation = false,
        public int $stepId = 0,
    ) {}
}
