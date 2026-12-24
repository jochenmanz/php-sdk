<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;

/**
 * Exclusive slot while a failed nested turn rolls back the shared states of `$active`, which holds the enclosing turns.
 *
 * Refuses new turns and deactivations with `ActorBusy`. Any already-running enclosing turn that exits while this
 * rollback is in flight poisons the activation.
 *
 * @internal
 */
final readonly class RollingBackNested implements Slot
{
    public function __construct(
        private NestedRollbackTicket $ticket,
        private Active $active,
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

    /** What is left after the rollback, or null when every enclosing turn has left meanwhile, and failed. */
    // @mago-expect lint:no-boolean-flag-parameter — outcome of the rollback
    public function rolledBack(bool $ok): ?Active
    {
        return $ok && !$this->active->isIdle() ? $this->active : $this->active->unwound($this->ticket);
    }

    /** An enclosing turn that leaves poisons the activation, because the states it shares are being rolled back. */
    #[\Override]
    public function unwound(object $ticket): ?Slot
    {
        if ($ticket instanceof TurnTicket) {
            $left = $this->active->withoutTurn($ticket->turnId);

            return new self($this->ticket, $left->withRetentionRaisedTo(Retention::Poison));
        }

        return $this->active->unwound($ticket);
    }
}
