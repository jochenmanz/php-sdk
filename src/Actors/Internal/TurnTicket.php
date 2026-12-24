<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;

/**
 * @internal
 */
final readonly class TurnTicket
{
    public function __construct(
        public string $key,
        public int $turnId,
        public ActorReference $reference,
        public Actor $actor,
        public bool $isDeactivationTurn,
    ) {}

    /** No other turn has called a deactivation, so none would learn that its changes were undone with it. */
    public function failsOpenTurns(TurnExit $exit): bool
    {
        return $this->isDeactivationTurn && $exit === TurnExit::Threw;
    }
}
