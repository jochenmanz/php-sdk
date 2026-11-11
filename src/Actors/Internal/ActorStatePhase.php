<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * An `ActorState` is built first and initialized by the runtime second. Until `init()` its declared properties are
 * plain memory, so nothing it holds is tracked or saved.
 *
 * @internal
 */
enum ActorStatePhase
{
    case Uninitialized;
    case Ready;
}
