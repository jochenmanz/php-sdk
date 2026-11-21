<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;

/**
 * Generation- and turn-bound ticket authorizing one turn on an active actor generation.
 *
 * @internal
 */
final readonly class TurnTicket
{
    // @mago-expect lint:excessive-parameter-list — ticket carries generation, turn identity, actor, reference, and turn flags
    public function __construct(
        public string $key,
        public int $gen,
        public int $turnId,
        public ActorReference $reference,
        public Actor $actor,
        public bool $isDeactivationTurn = false,
        public bool $warnDeferredCollision = false,
    ) {}
}
