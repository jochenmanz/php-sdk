<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;

/**
 * Exclusive slot while `CacheInterface::clearActor()` runs for a retiring or failed activation.
 *
 * Keeps `$actor` bound in `$byInstance` until clearing finishes or unwinds so direct `deactivateActor($actor)` during
 * clearing is refused with `ActorBusy` under this slot's reference.
 *
 * @internal
 */
final readonly class Clearing
{
    public function __construct(
        public int $gen,
        public ActorReference $reference,
        public ?Actor $actor,
    ) {}
}
