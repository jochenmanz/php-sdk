<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;

/**
 * What {@see KeyLedger} records for a key that is not vacant. Every slot except {@see Active} is exclusive: no turn can
 * start until the holder of its ticket finishes or unwinds the phase.
 *
 * @internal
 */
interface Slot
{
    /** False for a ticket of an earlier phase, activation or turn. */
    public function isHeldBy(object $ticket): bool;

    public function actor(): ?Actor;

    /**
     * What is left of the slot when the holder of `$ticket` gives up, or null when the key becomes vacant.
     */
    public function unwound(object $ticket): ?self;
}
