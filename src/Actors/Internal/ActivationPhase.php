<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Where an activated actor stands. While turns run, the phase records what happens once the outermost turn ended:
 * the activation is kept, dropped with its cache cleared, or dropped after a nested turn failed. From the moment the
 * outermost turn left until the activation is kept or gone, no turn may begin on it.
 *
 * A failed or retiring activation stays in the runtime's map until it is gone, so no replacement can appear while an
 * enclosing turn still uses it or while its cache is cleared. An actor that is not activated has no phase; it is not in
 * the runtime's map.
 *
 * @internal
 */
enum ActivationPhase
{
    /** Between turns. */
    case Idle;

    /** Turns run, and the activation is kept once the outermost one committed. */
    case InTurn;

    /** Turns run, and the activation is dropped and its cache cleared once the outermost one committed. */
    case DeactivationRequested;

    /** Turns run after a nested turn failed, and the activation is dropped once the outermost one ended. */
    case Failed;

    /** The outermost turn left and commits. The activation is kept afterwards. */
    case Committing;

    /** The outermost turn left and commits or rolls back. The activation is dropped afterwards. */
    case Ending;

    /** Dropped. Its cache is cleared, if a deactivation was requested, before it leaves the runtime's map. */
    case Retiring;
}
