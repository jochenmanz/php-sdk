<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorState;

/**
 * @internal
 */
final readonly class SettleTicket
{
    /**
     * @param array<string, ActorState> $states
     */
    public function __construct(
        public string $key,
        public int $gen,
        public SettleOp $op,
        public array $states,
        public int $stepId = 0,
    ) {}
}
