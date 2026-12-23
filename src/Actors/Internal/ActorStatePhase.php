<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * An `ActorState` is constructed before the runtime initializes it. Until `init()` runs, its declared properties are
 * ordinary PHP properties, so reads and writes are not tracked or saved. While a commit is in flight the state is
 * `Committing`: reads still proceed, but writes, rollbacks, and concurrent saves are rejected so they cannot race the
 * in-flight transaction.
 *
 * @internal
 */
enum ActorStatePhase
{
    case Uninitialized;
    case Ready;
    case Committing;
}
