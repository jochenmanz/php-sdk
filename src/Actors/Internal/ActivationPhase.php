<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Where an activated actor stands: between turns, inside a turn, inside a turn that asked for the actor to be
 * deactivated once it ends, or inside a turn after a nested turn failed. A failed activation stays in the runtime's map
 * until its outermost turn ends, so no replacement can appear while an enclosing turn still uses it. An actor that is
 * not activated has no phase; it is not in the runtime's map.
 *
 * @internal
 */
enum ActivationPhase
{
    case Idle;
    case InTurn;
    case DeactivationRequested;
    case Failed;
}
