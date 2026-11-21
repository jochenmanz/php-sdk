<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;

/**
 * Exclusive slot while the outermost turn commits or rolls back state.
 *
 * @internal
 */
final readonly class Settling
{
    /**
     * @param array<string, ActorState> $states
     */
    // @mago-expect lint:excessive-parameter-list — readonly slot snapshot carrying settlement operation and retention
    public function __construct(
        public int $gen,
        public ActorReference $reference,
        public Actor $actor,
        public array $states,
        public SettleOp $op,
        public Retention $retention,
        public int $stepId = 0,
    ) {}
}
