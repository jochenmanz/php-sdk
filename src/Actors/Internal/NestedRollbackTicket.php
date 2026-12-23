<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorState;

/**
 * @internal
 */
final readonly class NestedRollbackTicket
{
    /**
     * @param array<string, ActorState> $states
     */
    public function __construct(
        public string $key,
        public array $states,
    ) {}
}
