<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Client\Internal\OutgoingCalls;

/**
 * @internal
 */
final readonly class TurnTicket
{
    /**
     * @param ?OutgoingCalls $outgoingCalls null when no caller relies on the success of the turn, as for a deactivation
     */
    // @mago-expect lint:excessive-parameter-list — readonly snapshot of one turn
    public function __construct(
        public string $key,
        public int $turnId,
        public ActorReference $reference,
        public Actor $actor,
        public bool $isDeactivationTurn,
        public ?OutgoingCalls $outgoingCalls,
        public EnclosingCalls $enclosing,
    ) {}

    /** No other turn has called a deactivation, so none would learn that its changes were undone with it. */
    public function failsOpenTurns(TurnExit $exit): bool
    {
        return $this->isDeactivationTurn && $exit === TurnExit::Threw;
    }
}
