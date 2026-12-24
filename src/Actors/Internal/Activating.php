<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;

/**
 * Exclusive slot while an actor is created and `onActivation()` runs.
 *
 * @internal
 */
final readonly class Activating implements Slot
{
    public function __construct(
        private ActivationTicket $ticket,
        private ?Actor $actor = null,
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

    public function withActor(Actor $actor): self
    {
        return clone($this, ['actor' => $actor]);
    }
}
