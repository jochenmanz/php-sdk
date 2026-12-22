<?php

declare(strict_types=1);

namespace Dapr\Exceptions\Http;

use Dapr\Actors\ActorReference;

/**
 * The actor is being activated, or its outermost turn is committing its state or ending its activation, so no turn can
 * begin on it yet. The call did not run and changed nothing. Retry it: once that ended, it runs on the activation, or on
 * a fresh one if that turn deactivated the actor or failed. The actor callback answers `503 ERR_ACTOR_BUSY` when its
 * own call was refused.
 */
class ActorBusy extends HttpException
{
    public function __construct(
        public readonly ActorReference $reference,
    ) {
        parent::__construct(
            "Actor {$reference->getActorType()}/{$reference->getActorId()} cannot begin a turn right now; retry the call",
        );
    }
}
