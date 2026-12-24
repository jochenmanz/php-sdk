<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * @internal
 */
final readonly class SettleTicket
{
    public function __construct(
        public string $key,
        public ActorStates $states,
    ) {}
}
