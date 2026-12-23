<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;

/**
 * @internal
 */
final readonly class Active
{
    /**
     * @param array<string, ActorState> $states
     * @param array<int, true> $openTurns
     * @param ?string $chain reentrancy token of the outermost turn; null when it did not come from the sidecar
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
        public ?string $chain = null,
    ) {}

    public function withTurnOpened(int $turnId): self
    {
        return clone($this, ['turns' => $this->turns + 1, 'openTurns' => $this->openTurns + [$turnId => true]]);
    }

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

    public function withChain(?string $chain): self
    {
        return clone($this, ['chain' => $chain]);
    }

    public function withHookCalled(): self
    {
        return clone($this, ['hookCalled' => true]);
    }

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
            chain: $this->chain,
        );
    }
}
