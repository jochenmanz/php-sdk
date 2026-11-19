<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Http\ActorBusy;

/**
 * The loan of one actor callback, passed to `ActorRuntime::resolveActor()` as its callable. The base runtime records the
 * `ActorBusy` with which it refused this very loan for the callback's own reference, before the loan ran. The callback
 * then tells that refusal, which is safe to retry, from any other `ActorBusy`: one that a subclass's `resolveActor()`
 * override, a hook or a call to another actor raised, possibly after something already changed.
 *
 * @internal
 */
final class CallbackLoan
{
    private bool $ran = false;

    private ?ActorBusy $refusal = null;

    /** @param Closure(Actor): mixed $loan */
    public function __construct(
        public readonly ActorReference $reference,
        private readonly Closure $loan,
    ) {}

    public function __invoke(Actor $actor): mixed
    {
        $this->ran = true;

        return ($this->loan)($actor);
    }

    /** Called by the base runtime when it refuses to admit this loan for `$reference`. */
    public function refuse(ActorReference $reference, ActorBusy $busy): void
    {
        if ($reference === $this->reference && !$this->ran) {
            $this->refusal = $busy;
        }
    }

    /** Whether `$busy` is the base runtime's refusal of this loan, which never ran. */
    public function wasRefusedWith(ActorBusy $busy): bool
    {
        return !$this->ran && $this->refusal === $busy;
    }
}
