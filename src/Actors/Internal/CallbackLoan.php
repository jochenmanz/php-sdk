<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\Http\NotFound;

/**
 * The loan of one actor callback, passed to `ActorRuntime::resolveActor()` as its callable. The base runtime records
 * the `ActorBusy` with which its admission refused this very loan, or the `NotFound` with which lookup, registration,
 * method admission, or activation failed for the callback's own reference, where it throws it. The callback then tells those
 * callback-owned failures apart from any `ActorBusy` or `NotFound` that a subclass's `resolveActor()` override, a
 * logger, or a call inside the turn raised, possibly after something changed.
 *
 * @internal
 */
final class CallbackLoan
{
    /** Waiting or invoked, or the exact `ActorBusy`/`NotFound` with which the base runtime failed the loan before it ran. */
    private LoanPhase|ActorBusy|NotFound $phase = LoanPhase::Waiting;

    /** @param Closure(Actor): mixed $loan */
    public function __construct(
        public readonly ActorReference $reference,
        private readonly Closure $loan,
        public readonly ?string $method = null,
        public readonly bool $deactivating = false,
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

    /**
     * Called by the base runtime when lookup, registration, method admission, or activation fails with `NotFound` for `$reference`.
     * Only a failure for the callback's own reference object, before the loan ran, counts.
     */
    public function notFound(ActorReference $reference, NotFound $notFound): void
    {
        if ($reference === $this->reference && $this->phase !== LoanPhase::Invoked) {
            $this->phase = $notFound;
        }
    }

    /** Whether `$notFound` is the base runtime's lookup or activation failure of this loan, which never ran. */
    public function wasNotFoundWith(NotFound $notFound): bool
    {
        return $this->phase === $notFound;
    }
}
