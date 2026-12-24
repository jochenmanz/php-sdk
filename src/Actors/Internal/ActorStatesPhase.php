<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Whether the states of an activation may be saved or rolled back now. Their objects can be read and written at any time.
 *
 * @internal
 */
enum ActorStatesPhase
{
    case Ready;
    case Saving;
    case RollingBack;
    /** For good: they may have changes of a failed turn. */
    case Discarded;
}
