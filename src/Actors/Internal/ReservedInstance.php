<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * What an {@see ActivationReservation} holds before the factory produced the instance, which it holds from then on.
 *
 * @internal
 */
enum ReservedInstance
{
    /** The factory builds the actor. No deactivation can address the instance yet. */
    case Building;
}
