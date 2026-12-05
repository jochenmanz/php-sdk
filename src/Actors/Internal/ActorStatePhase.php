<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * An `ActorState` is built first and initialized by the runtime second. Until `init()` its declared properties are
 * plain memory, so nothing it holds is tracked or saved. While a commit is in flight the state is `Committing`: reads
 * go on, but a write, rollback or second save would race the transaction that is on its way to the sidecar, so they
 * are refused.
 *
 * @internal
 */
enum ActorStatePhase
{
    case Uninitialized;
    case Ready;
    case Committing;
}
