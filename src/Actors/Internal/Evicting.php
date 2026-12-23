<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;

/**
 * Exclusive slot while an actor without an activation runs `onDeactivation()` and its cache is cleared.
 *
 * @internal
 */
final readonly class Evicting implements Slot
{
    public function __construct(
        private EvictTicket $ticket,
        private Actor $actor,
    ) {}

    #[\Override]
    public function isHeldBy(object $ticket): bool
    {
        return $ticket === $this->ticket;
    }

    #[\Override]
    public function actor(): Actor
    {
        return $this->actor;
    }

    #[\Override]
    public function unwound(object $ticket): null
    {
        return null;
    }
}
