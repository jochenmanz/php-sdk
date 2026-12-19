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

    /** Copy with `$turnId` admitted as one more open turn. */
    public function withTurnOpened(int $turnId): self
    {
        return clone($this, ['turns' => $this->turns + 1, 'openTurns' => $this->openTurns + [$turnId => true]]);
    }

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

    public function withHookCalled(): self
    {
        return clone($this, ['hookCalled' => true]);
    }

    /** The exclusive nested-rollback slot for this generation, keeping its remaining turns. */
    public function rollingBack(int $stepId, Retention $retention): RollingBackNested
    {
        return new RollingBackNested(
            gen: $this->gen,
            reference: $this->reference,
            actor: $this->actor,
            states: $this->states,
            turns: $this->turns,
            retention: $retention,
            hookCalled: $this->hookCalled,
            openTurns: $this->openTurns,
            stepId: $stepId,
        );
    }
}
