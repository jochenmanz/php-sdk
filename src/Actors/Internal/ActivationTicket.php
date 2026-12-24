<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Client\Internal\OutgoingCalls;

/**
 * @internal
 */
final readonly class ActivationTicket
{
    /**
     * @param ?string $chain reentrancy token of the turn to start; null when it did not come from the sidecar
     */
    public function __construct(
        public string $key,
        public ActorReference $reference,
        public ?string $chain,
        public ?OutgoingCalls $outgoingCalls = null,
    ) {}
}
