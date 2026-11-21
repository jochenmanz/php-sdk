<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;

/**
 * Live slot for an activated actor. Idle when `$turns === 0`; shared by reentrant/nested turns when `$turns > 0`.
 *
 * @internal
 */
final readonly class Active
{
    /**
     * @param array<string, ActorState> $states
     * @param array<int, true> $openTurns
     */
    // @mago-expect lint:excessive-parameter-list — readonly slot snapshot carrying generation, states, and turn accounting
    public function __construct(
        public int $gen,
        public ActorReference $reference,
        public Actor $actor,
        public array $states,
        public int $turns,
        public Retention $retention,
        public bool $hookCalled,
        public array $openTurns = [],
    ) {}
}
