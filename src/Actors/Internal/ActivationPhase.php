<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Where an activated actor stands: between turns, inside a turn, or inside a turn that asked for the actor to be
 * deactivated once it ends. An actor that is not activated has no phase; it is not in the runtime's map.
 *
 * @internal
 */
enum ActivationPhase
{
    case Idle;
    case InTurn;
    case DeactivationRequested;
}
