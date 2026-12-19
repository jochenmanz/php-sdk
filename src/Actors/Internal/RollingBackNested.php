<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;

/**
 * Exclusive slot while a failed nested turn rolls back shared `$states` (`CacheInterface::reset()`).
 *
 * Refuses new turns and deactivations with `ActorBusy`. Any already-running enclosing turn that exits while this
 * rollback is in flight poisons the generation and leaves settlement to the rollback owner once `$turns === 0`.
 *
 * @internal
 */
final readonly class RollingBackNested
{
    /**
     * @param array<string, ActorState> $states
     * @param array<int, true> $openTurns
     */
    // @mago-expect lint:excessive-parameter-list — readonly slot snapshot carrying rollback ownership and enclosing turns
    public function __construct(
        public int $gen,
        public ActorReference $reference,
        public Actor $actor,
        public array $states,
        public int $turns,
        public Retention $retention,
        public bool $hookCalled,
        public array $openTurns = [],
        public int $stepId = 0,
    ) {}

    /** Copy with the open turn `$turnId` closed. */
    public function withoutTurn(int $turnId): self
    {
        $openTurns = $this->openTurns;
        unset($openTurns[$turnId]);

        return clone($this, ['turns' => $this->turns - 1, 'openTurns' => $openTurns]);
    }

    public function withRetention(Retention $retention): self
    {
        return clone($this, ['retention' => $retention]);
    }

    /** The shared `Active` slot that resumes once the rollback ends, keeping the enclosing turns. */
    public function resume(Retention $retention): Active
    {
        return new Active(
            gen: $this->gen,
            reference: $this->reference,
            actor: $this->actor,
            states: $this->states,
            turns: $this->turns,
            retention: $retention,
            hookCalled: $this->hookCalled,
            openTurns: $this->openTurns,
        );
    }
}
