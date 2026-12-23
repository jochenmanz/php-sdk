<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;

/**
 * Exclusive slot while `CacheInterface::clearActor()` runs for a retiring or failed activation.
 *
 * The activation keeps its actor until clearing finishes or unwinds, so a direct `deactivateActor($actor)` during
 * clearing is refused with `ActorBusy`.
 *
 * @internal
 */
final readonly class Clearing implements Slot
{
    public function __construct(
        private ClearTicket $ticket,
        private ?Actor $actor,
    ) {}

    #[\Override]
    public function isHeldBy(object $ticket): bool
    {
        return $ticket === $this->ticket;
    }

    #[\Override]
    public function actor(): ?Actor
    {
        return $this->actor;
    }

    #[\Override]
    public function unwound(object $ticket): null
    {
        return null;
    }
}
