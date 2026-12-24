<?php

declare(strict_types=1);

namespace Dapr\Exceptions\Internal;

use Dapr\Actors\ActorReference;

/**
 * The actor is currently activating, committing, or deactivating its outermost turn, so a new turn cannot start yet.
 * The rejected call did not execute and had no effect; retry once the transition completes (it will run on the
 * existing activation, or on a fresh one if the turn deactivated the actor or failed). The callback handler responds
 * with `503 ERR_ACTOR_BUSY`.
 *
 * @internal
 */
final class ActorBusy extends HttpException
{
    public function __construct(
        public readonly ActorReference $reference,
    ) {
        parent::__construct(
            "Actor {$reference->actorType}/{$reference->id} cannot begin a turn right now; retry the call",
        );
    }
}
