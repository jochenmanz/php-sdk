<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;

/**
 * Exclusive slot while an actor key runs pre-activation clearing, construction, state resolution, and `onActivation()`.
 *
 * @internal
 */
final readonly class Activating
{
    // @mago-expect lint:excessive-parameter-list — readonly slot snapshot carrying all activation phase flags
    public function __construct(
        public int $gen,
        public ActorReference $reference,
        public bool $clearFirst,
        public ?Actor $actor = null,
        public bool $preActivationCleared = false,
        public bool $statesResolved = false,
        public bool $deferredClear = false,
    ) {}

    public function withActor(Actor $actor): self
    {
        return clone($this, ['actor' => $actor]);
    }

    public function withPreActivationCleared(): self
    {
        return clone($this, ['preActivationCleared' => true]);
    }

    public function withStatesResolved(): self
    {
        return clone($this, ['statesResolved' => true]);
    }

    public function withDeferredClear(): self
    {
        return clone($this, ['deferredClear' => true]);
    }
}
