<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;

/**
 * Exclusive slot while a turn commits. `$active` holds the turns that are still open; without any, its retention decides
 * what happens to the activation afterwards.
 *
 * A turn that leaves meanwhile fails, because its changes may have missed the commit.
 *
 * @internal
 */
final readonly class Settling implements Slot
{
    public function __construct(
        public SettleTicket $ticket,
        public Active $active,
    ) {}

    #[\Override]
    public function isHeldBy(object $ticket): bool
    {
        return $ticket === $this->ticket || $this->active->isHeldBy($ticket);
    }

    #[\Override]
    public function actor(): Actor
    {
        return $this->active->actor();
    }

    /** What is left after the commit, or null when the key becomes vacant. */
    public function committed(): ?Active
    {
        return !$this->active->isIdle() || $this->active->retention === Retention::Keep ? $this->active : null;
    }

    #[\Override]
    public function unwound(object $ticket): ?Slot
    {
        return $ticket instanceof TurnTicket
            ? new self(
                $this->ticket,
                $this->active->withoutTurn($ticket->turnId)->withRetentionRaisedTo(Retention::Poison),
            )
            : $this->active->unwound($ticket);
    }
}
