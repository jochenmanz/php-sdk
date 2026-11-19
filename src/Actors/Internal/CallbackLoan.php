<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Http\ActorBusy;

/**
 * The loan of one actor callback, passed to `ActorRuntime::resolveActor()` as its callable. The base runtime records the
 * `ActorBusy` with which its admission refused this very loan for the callback's own reference, where it throws it. The
 * callback then tells that refusal, which is safe to retry, from any other `ActorBusy`: one that a subclass's
 * `resolveActor()` override, a hook, a logger or a call to another actor raised, possibly after something changed.
 *
 * @internal
 */
final class CallbackLoan
{
    /** Waiting or invoked, or the exact `ActorBusy` with which the base runtime refused the loan before it ran. */
    private LoanPhase|ActorBusy $phase = LoanPhase::Waiting;

    /** @param Closure(Actor): mixed $loan */
    public function __construct(
        public readonly ActorReference $reference,
        private readonly Closure $loan,
    ) {}

    public function __invoke(Actor $actor): mixed
    {
        $this->phase = LoanPhase::Invoked;

        return ($this->loan)($actor);
    }

    /**
     * Called by the base runtime's admission when it refuses this loan for `$reference`. Only a refusal for the
     * callback's own reference object, before the loan ran, counts. A later refusal replaces an earlier one, as when
     * an override catches the first and asks again.
     */
    public function refuse(ActorReference $reference, ActorBusy $busy): void
    {
        if ($reference === $this->reference && $this->phase !== LoanPhase::Invoked) {
            $this->phase = $busy;
        }
    }

    /** Whether `$busy` is the base runtime's refusal of this loan, which never ran. */
    public function wasRefusedWith(ActorBusy $busy): bool
    {
        return $this->phase === $busy;
    }
}
