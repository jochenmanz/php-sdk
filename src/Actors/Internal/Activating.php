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
        public ActivationTicket $ticket,
        private ?Actor $actor = null,
        public bool $preActivationCleared = false,
        public bool $statesResolved = false,
        public bool $deferredClear = false,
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

    public function withPreActivationCleared(): self
    {
        return clone($this, ['preActivationCleared' => true]);
    }

    public function withStatesResolved(): self
    {
        return clone($this, ['statesResolved' => true]);
    }

    public function withDeferredClear(): self
    {
        return clone($this, ['deferredClear' => true]);
    }

    public function needsClearing(): bool
    {
        return $this->ticket->clearFirst && !$this->preActivationCleared;
    }

    /** Whether an activation that is abandoned now may leave a stale cache behind. */
    public function mayLeaveStaleCache(): bool
    {
        return $this->ticket->clearFirst || $this->statesResolved || $this->deferredClear || $this->actor !== null;
    }
}
