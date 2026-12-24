<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Client\Internal\OutgoingCalls;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Exceptions\Internal\NotFound;

/**
 * Wraps an actor callback passed to `ActorRuntime::resolveActor()`. Records any admission `ActorBusy` or
 * lookup/registration/activation `NotFound` thrown for the callback's own reference so the HTTP layer can distinguish
 * callback-owned rejections from exceptions raised later by user code, overrides, or loggers.
 *
 * @internal
 */
final class CallbackLoan
{
    private LoanPhase|ActorBusy|NotFound $phase = LoanPhase::Waiting;

    /**
     * @param Closure(Actor): mixed $loan
     * @param string $chain reentrancy token of the call, empty without one
     * @param ?OutgoingCalls $outgoingCalls null for a deactivation, which reports no result to a caller
     */
    // @mago-expect lint:excessive-parameter-list — readonly facts about one callback
    public function __construct(
        public readonly ActorReference $reference,
        private readonly Closure $loan,
        public readonly ?string $method = null,
        public readonly bool $deactivating = false,
        public readonly string $chain = '',
        public readonly ?OutgoingCalls $outgoingCalls = null,
    ) {}

    public function __invoke(Actor $actor): mixed
    {
        $this->phase = LoanPhase::Invoked;

        return ($this->loan)($actor);
    }

    /**
     * Records an admission refusal for `$reference` before the loan runs. A later refusal replaces an earlier one
     * (e.g., if a subclass override catches and retries).
     */
    public function refuse(ActorReference $reference, ActorBusy $busy): void
    {
        if ($reference === $this->reference && $this->phase !== LoanPhase::Invoked) {
            $this->phase = $busy;
        }
    }

    public function wasRefusedWith(ActorBusy $busy): bool
    {
        return $this->phase === $busy;
    }

    /**
     * Records a lookup, registration, method admission, or activation `NotFound` for `$reference` before the loan runs.
     */
    public function notFound(ActorReference $reference, NotFound $notFound): void
    {
        if ($reference === $this->reference && $this->phase !== LoanPhase::Invoked) {
            $this->phase = $notFound;
        }
    }

    public function wasNotFoundWith(NotFound $notFound): bool
    {
        return $this->phase === $notFound;
    }
}
