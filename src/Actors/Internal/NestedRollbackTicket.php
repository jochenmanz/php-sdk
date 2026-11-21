<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorState;

/**
 * Exclusive ticket authorizing rollback of shared `$states` after a failed nested turn.
 *
 * @internal
 */
final readonly class NestedRollbackTicket
{
    /**
     * @param array<string, ActorState> $states
     */
    public function __construct(
        public string $key,
        public int $gen,
        public array $states,
        public int $stepId = 0,
    ) {}
}
