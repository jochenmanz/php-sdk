<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Client\Internal\OutgoingCalls;

/**
 * An activation that runs turns, or waits for the next one.
 *
 * @internal
 */
final readonly class Active implements Slot
{
    /**
     * @param array<int, ?OutgoingCalls> $openTurns the calls that each one makes, by turn ID
     * @param ?string $chain reentrancy token of the outermost turn; null when it did not come from the sidecar
     * @param int $outermostTurn ID of the turn that started while no other was open; it may have left before the others
     */
    // @mago-expect lint:excessive-parameter-list — readonly snapshot of one activation and its open turns
    public function __construct(
        public ActorReference $reference,
        private Actor $actor,
        public ActorStates $states,
        public Retention $retention,
        public bool $hookCalled = false,
        public array $openTurns = [],
        private ?string $chain = null,
        public int $outermostTurn = 0,
    ) {}

    #[\Override]
    public function isHeldBy(object $ticket): bool
    {
        return $ticket instanceof TurnTicket && array_key_exists($ticket->turnId, $this->openTurns);
    }

    #[\Override]
    public function actor(): Actor
    {
        return $this->actor;
    }

    #[\Override]
    public function unwound(object $ticket): ?self
    {
        $left = $ticket instanceof TurnTicket ? $this->withoutTurn($ticket->turnId) : $this;

        return $left->isIdle() ? null : $left->withRetentionRaisedTo(Retention::Poison);
    }

    public function isIdle(): bool
    {
        return $this->openTurns === [];
    }

    /**
     * @param ?string $chain reentrancy token of a call from the sidecar, empty without one; null for a turn that may nest
     *                       in any case
     */
    public function admits(?string $chain): bool
    {
        return $this->isIdle() || $chain === null || $chain !== '' && $chain === $this->chain;
    }

    /** The outermost turn decides which call chain may nest. */
    public function withTurn(int $turnId, ?string $chain, ?OutgoingCalls $calls): self
    {
        return clone($this, [
            'openTurns' => $this->openTurns + [$turnId => $calls],
            'chain' => $this->isIdle() ? $chain : $this->chain,
            'outermostTurn' => $this->isIdle() ? $turnId : $this->outermostTurn,
        ]);
    }

    public function withoutTurn(int $turnId): self
    {
        $openTurns = $this->openTurns;
        unset($openTurns[$turnId]);

        return clone($this, ['openTurns' => $openTurns]);
    }

    /** Poison also discards the states, so that no turn, open or committing, saves the changes of a failed one. */
    public function withRetentionRaisedTo(Retention $retention): self
    {
        if ($retention === Retention::Poison) {
            $this->states->discard();
        }

        return clone($this, ['retention' => $this->retention->raise($retention)]);
    }

    public function withHookCalled(): self
    {
        return clone($this, ['hookCalled' => true]);
    }
}
