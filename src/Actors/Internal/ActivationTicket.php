<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;

/**
 * @internal
 */
final readonly class ActivationTicket
{
    /**
     * @param bool $clearFirst whether the cache may be stale, so that it must be cleared before states are resolved
     * @param ?string $chain reentrancy token of the turn to start; null when it did not come from the sidecar
     */
    public function __construct(
        public string $key,
        public ActorReference $reference,
        public bool $clearFirst,
        public ?string $chain,
    ) {}
}
