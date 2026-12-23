<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;

/**
 * Exclusive slot while the outermost turn commits or rolls back. `$active` has no open turns; its retention decides what
 * happens to the activation afterwards.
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
        return $ticket === $this->ticket;
    }

    #[\Override]
    public function actor(): Actor
    {
        return $this->active->actor();
    }

    #[\Override]
    public function unwound(object $ticket): null
    {
        return null;
    }
}
