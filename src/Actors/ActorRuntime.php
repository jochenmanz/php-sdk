<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ActivationTicket;
use Dapr\Actors\Internal\Active;
use Dapr\Actors\Internal\CallbackLoan;
use Dapr\Actors\Internal\ClearTicket;
use Dapr\Actors\Internal\EvictTicket;
use Dapr\Actors\Internal\KeyLedger;
use Dapr\Actors\Internal\NestedRollbackTicket;
use Dapr\Actors\Internal\PoisonedTurn;
use Dapr\Actors\Internal\SettleOp;
use Dapr\Actors\Internal\SettleTicket;
use Dapr\Actors\Internal\SharedTurn;
use Dapr\Actors\Internal\TurnExit;
use Dapr\Actors\Internal\TurnTicket;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Helpers\Hydrator;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

// @mago-expect lint:cyclomatic-complexity — coordinates KeyLedger ticket scopes for activation, turns, settlement and deactivation
// @mago-expect lint:kan-defect — single runtime shell driving KeyLedger transitions and effect boundaries
// @mago-expect lint:too-many-methods — activation, turn execution, rollback, settlement, clearing and deactivation helpers
class ActorRuntime
{
    private readonly KeyLedger $ledger;
    /** @var \WeakMap<Actor, class-string<Actor>> */
    private \WeakMap $registeredClasses;

    /**
     * @param ActorHandler|null $actorHandler Serves the timer and reminder helpers of actors that use
     *                                        {@see ActorTrait} and whose object factory left them unbound, from
     *                                        `onActivation()` on. Without it, such helpers stay uninitialized as
     *                                        before. Helpers the factory bound through `init()` address the type and
     *                                        id the sidecar called either way.
     */
    public function __construct(
        private ActorConfig $actorConfig,
        private ActorStateManager $stateManager,
        private ObjectFactory $factory,
        private LoggerInterface $logger,
        private ?ActorHandler $actorHandler = null,
    ) {
        $this->ledger = new KeyLedger();
        $this->registeredClasses = new \WeakMap();
    }

    /**
     * Runs `$loan` as a turn on the activation of `$reference`, activating the actor first if needed. Turns that begin
     * while another runs, such as reentrant calls, nest in it, and the outermost one commits.
     *
     * @param callable(Actor): mixed $loan
     *
     * @throws NotFound When lookup, registration, callback admission, or activation fails. A `NotFound`
     *                  that `$loan` throws passes through as its failure.
     * @throws TaskCancelled When the task's group is cancelled while `onActivation()` waits on a call; the
     *                       activation is cleaned up first, and the next turn activates again.
     * @throws ActorBusy While the actor is being activated, rolling back a nested turn, committing, clearing, or
     *                   evicting, before anything runs. Retry the call once that ended. An `ActorBusy` that `$loan`
     *                   throws, from a call to another actor, passes through as its failure.
     */
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        $callback = $loan instanceof CallbackLoan ? $loan : null;
        try {
            $key = $this->inboundActivationKey($reference);
            $class = $this->registeredClass($reference);
            $this->checkAdmission($key, $class, $callback);
            $admitted = $this->ledger->admitTurn($reference);
            $turnTicket = $admitted instanceof ActivationTicket ? $this->activate($class, $admitted) : $admitted;
        } catch (ActorBusy $busy) {
            $callback?->refuse($reference, $busy);

            throw $busy;
        } catch (NotFound $notFound) {
            $callback?->notFound($reference, $notFound);

            throw $notFound;
        }

        return $this->executeTurn($turnTicket, $loan);
    }

    /** @param class-string<Actor> $class */
    private function checkAdmission(string $key, string $class, ?CallbackLoan $callback): void
    {
        if ($callback?->deactivating) {
            return;
        }

        $slot = $this->ledger->slot($key);
        if ($slot instanceof Active) {
            $boundClass = $this->registeredClasses[$slot->actor];
            if (
                $boundClass !== $class
                && new ReflectionClass($boundClass)->getName() !== new ReflectionClass($class)->getName()
            ) {
                throw new NotFound('Actor registration changed while the actor was active');
            }
        }

        if (
            $callback !== null
            && $callback->method !== null
            && $this->actorConfig->remoteMethod($class, $callback->method) === null
        ) {
            throw new NotFound("Actor '{$callback->reference->getActorType()}' has no method '{$callback->method}'");
        }
    }

    /**
     * Builds the actor of an activating key, binds the fresh instance in the ledger, and runs `onActivation()`.
     *
     * @param class-string<Actor> $class
     *
     * @throws NotFound
     * @throws TaskCancelled
     */
    private function activate(string $class, ActivationTicket $ticket): TurnTicket
    {
        $states = [];
        try {
            try {
                $states = $this->prepareActivationStates($class, $ticket);
                $actor = $this->makeActor($class, $ticket->reference, $states);

                $existingOwnerKey = $this->ledger->bindInstance($ticket, $actor);
                if ($existingOwnerKey === null) {
                    return $this->completeActivation($ticket, $actor, $class, $states);
                }
            } catch (\Throwable $exception) {
                $clearingError = $this->abortActivation($ticket, $states);

                throw $this->activationFailed($ticket->reference, $exception, $clearingError);
            }

            throw $this->failDuplicateActivation($ticket, $actor, $existingOwnerKey, $states);
        } finally {
            $this->ledger->unwindActivation($ticket);
        }
    }

    /**
     * @param class-string<Actor> $class
     * @param array<string, ActorState> $states
     */
    private function completeActivation(
        ActivationTicket $ticket,
        Actor $actor,
        string $class,
        array $states,
    ): TurnTicket {
        $this->registeredClasses[$actor] = $class;
        $this->initHelpers($actor, $ticket->reference);
        $actor->onActivation();

        return $this->ledger->succeedActivation($ticket, $actor, $states);
    }

    /**
     * @param class-string<Actor> $class
     * @param array<string, ActorState> $states
     */
    private function makeActor(string $class, ActorReference $reference, array $states): Actor
    {
        $actor = $this->factory->make($class, [...$states, 'id' => $reference->getActorId()]);
        if (!$actor instanceof $class) {
            throw new NotFound("Actor factory did not return an instance of '{$class}'");
        }

        return $actor;
    }

    /**
     * @param class-string<Actor> $class
     *
     * @return array<string, ActorState>
     */
    private function prepareActivationStates(string $class, ActivationTicket $ticket): array
    {
        if ($ticket->clearFirst) {
            $this->clearCache($ticket->reference);
            $this->ledger->markPreActivationCleared($ticket);
        }

        $this->ledger->markStatesResolved($ticket);

        return $this->stateManager->resolveStates($class, $ticket->reference);
    }

    /**
     * @param array<string, ActorState> $states
     */
    private function abortActivation(ActivationTicket $ticket, array $states): ?\Throwable
    {
        $clearTicket = $this->ledger->failActivation($ticket, $states);

        return $clearTicket !== null ? $this->runClear($clearTicket) : null;
    }

    /**
     * @param array<string, ActorState> $states
     */
    private function failDuplicateActivation(
        ActivationTicket $ticket,
        Actor $actor,
        string $existingOwnerKey,
        array $states,
    ): NotFound|TaskCancelled {
        $clearingError = $this->abortActivation($ticket, $states);
        $this->diagnose(
            LogLevel::CRITICAL,
            'Actor instance {class} for {type}/{id} is already held by live activation {owner}',
            [
                'class' => $actor::class,
                'type' => $ticket->reference->getActorType(),
                'id' => $ticket->reference->getActorId(),
                'owner' => $existingOwnerKey,
            ],
        );

        return $this->activationFailed(
            $ticket->reference,
            new NotFound(sprintf(
                "Actor instance '%s' for '%s/%s' is already held by live activation %s",
                $actor::class,
                $ticket->reference->getActorType(),
                $ticket->reference->getActorId(),
                $existingOwnerKey,
            )),
            $clearingError,
        );
    }

    /**
     * Executes a turn authorized by `$ticket`, guarding Fiber unwind and settling state when leaving.
     *
     * @param callable(Actor): mixed $loan
     */
    private function executeTurn(TurnTicket $ticket, callable $loan): mixed
    {
        try {
            if ($ticket->warnDeferredCollision) {
                $this->keptWhileDeactivating($ticket->reference);
            }

            try {
                if ($ticket->isDeactivationTurn && $this->ledger->claimDeactivationHook($ticket)) {
                    $ticket->actor->onDeactivation();
                }

                // @mago-expect analysis:mixed-assignment — callbacks may return any value, which resolveActor returns unchanged
                $result = $loan($ticket->actor);
            } catch (\Throwable $turnError) {
                $this->leaveFailedTurn($ticket);

                throw $turnError;
            }

            $this->leaveReturnedTurn($ticket);

            return $result;
        } finally {
            $this->ledger->unwindTurn($ticket);
        }
    }

    private function leaveFailedTurn(TurnTicket $ticket): void
    {
        $decision = $this->ledger->leaveTurn($ticket, TurnExit::Threw);
        if ($decision instanceof NestedRollbackTicket) {
            $this->runNestedRollback($decision);

            return;
        }

        if ($decision instanceof SettleTicket) {
            // The turn's own error takes precedence over a failed clear
            $this->runSettle($decision);
        }
    }

    private function leaveReturnedTurn(TurnTicket $ticket): void
    {
        $decision = $this->ledger->leaveTurn($ticket, TurnExit::Returned);
        if ($decision instanceof SharedTurn) {
            return;
        }

        if ($decision instanceof PoisonedTurn) {
            throw new IllegalStateTransition(
                'Actor turn cannot complete because a nested turn unwound or failed rollback',
            );
        }

        if ($decision instanceof SettleTicket) {
            $clearError = $this->runSettle($decision);
            if ($clearError !== null) {
                throw $clearError;
            }

            if ($decision->op === SettleOp::RollBack) {
                throw new IllegalStateTransition(
                    'Actor turn cannot commit because a nested turn unwound or failed rollback',
                );
            }
        }
    }

    /**
     * Executes an exclusive nested rollback, deferring outermost settlement if all enclosing turns exited meanwhile.
     */
    private function runNestedRollback(NestedRollbackTicket $ticket): void
    {
        try {
            $ok = $this->rollBackStates($ticket->states);
            $settleTicket = $this->ledger->finishNestedRollback($ticket, $ok);
        } finally {
            $this->ledger->unwindNestedRollback($ticket);
        }

        if ($settleTicket !== null) {
            // The nested turn's own error, rethrown by the caller, takes precedence over a failed clear
            $this->runSettle($settleTicket);
        }
    }

    /**
     * Executes exclusive outermost state commit or rollback and any required cache clearing.
     *
     * A failed commit throws. A failed clear after a rollback is returned, for the caller to throw or drop.
     */
    private function runSettle(SettleTicket $ticket): ?\Throwable
    {
        if ($ticket->op === SettleOp::Commit) {
            $this->runCommitSettle($ticket);

            return null;
        }

        try {
            $ok = $this->rollBackStates($ticket->states);
            $clearTicket = $this->ledger->finishSettle($ticket, ok: $ok);
        } finally {
            $this->ledger->unwindSettle($ticket);
        }

        return $clearTicket !== null ? $this->runClear($clearTicket) : null;
    }

    private function runCommitSettle(SettleTicket $ticket): void
    {
        $clearTicket = null;
        $commitError = null;
        try {
            try {
                $this->stateManager->commit($ticket->states);
            } catch (\Throwable $error) {
                $this->rollBackStates($ticket->states);
                $clearTicket = $this->ledger->finishSettle($ticket, ok: false);
                $commitError = $error;
            }

            if ($commitError === null) {
                $clearTicket = $this->ledger->finishSettle(
                    $ticket,
                    ok: true,
                    cacheClean: $this->areCachesClean($ticket->states),
                );
            }
        } finally {
            $this->ledger->unwindSettle($ticket);
        }

        $clearError = $clearTicket !== null ? $this->runClear($clearTicket) : null;
        // A failed commit takes precedence over a failed clear
        $error = $commitError ?? $clearError;
        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * @param array<string, ActorState> $states
     */
    private function areCachesClean(array $states): bool
    {
        foreach ($states as $state) {
            if (!$state->isLastCommitCacheClean()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Clears the actor cache under an exclusive `ClearTicket`, marking the key dirty on failure or Fiber unwind.
     *
     * Returns the clearing error instead of throwing it: the caller decides whether a primary failure takes precedence.
     */
    private function runClear(ClearTicket $ticket): ?\Throwable
    {
        try {
            try {
                $this->clearCache($ticket->reference);
            } catch (\Throwable $clearError) {
                $this->ledger->finishClear($ticket, ok: false);
                // A cancellation is the caller's own decision: no primary failure takes precedence over it
                if ($clearError instanceof TaskCancelled) {
                    throw $clearError;
                }

                return $clearError;
            }

            $this->ledger->finishClear($ticket, ok: true);

            return null;
        } finally {
            $this->ledger->unwindClear($ticket);
        }
    }

    /**
     * Runs `onDeactivation()` and clears cache for an unheld actor on a vacant key under an exclusive `EvictTicket`.
     */
    private function runEvict(EvictTicket $ticket, Actor $actor): void
    {
        try {
            try {
                $actor->onDeactivation();
            } catch (\Throwable $hookError) {
                $cleared = true;
                try {
                    $this->clearCache($ticket->reference);
                } catch (\Throwable $clearError) {
                    $cleared = false;
                    // A cancellation while clearing ends the eviction as the caller decided, not with the hook's error
                    if ($clearError instanceof TaskCancelled) {
                        $hookError = $clearError;
                    }
                }
                $this->ledger->finishEvict($ticket, ok: $cleared);

                throw $hookError;
            }

            try {
                $this->clearCache($ticket->reference);
            } catch (\Throwable $clearError) {
                $this->ledger->finishEvict($ticket, ok: false);

                throw $clearError;
            }

            $this->ledger->finishEvict($ticket, ok: true);
        } finally {
            $this->ledger->unwindEvict($ticket);
        }
    }

    /**
     * Rolls back every state object, catching failures so the ledger transition still runs cleanly.
     *
     * @param array<string, ActorState> $states
     */
    private function rollBackStates(array $states): bool
    {
        $ok = true;
        $cancelled = null;
        foreach ($states as $state) {
            try {
                $state->rollBack();
            } catch (\Throwable $error) {
                $ok = false;
                // Every state is still rolled back; the cancellation then ends the caller's step as it unwinds
                if ($error instanceof TaskCancelled) {
                    $cancelled ??= $error;
                }
            }
        }
        if ($cancelled !== null) {
            throw $cancelled;
        }

        return $ok;
    }

    /**
     * The activation failed, also with an `ActorBusy` from a call the hook made: it was not refused. The call reports
     * this `NotFound`, with the root error as its cause, whatever the logger does.
     */
    private function activationFailed(
        ActorReference $reference,
        \Throwable $exception,
        ?\Throwable $clearing,
    ): NotFound|TaskCancelled {
        // A cancellation is the caller's own decision, not a failure of the activation: it passes through unchanged
        $failure =
            $exception instanceof NotFound || $exception instanceof TaskCancelled
                ? $exception
                : $this->notLocated($exception);
        if ($clearing !== null) {
            $this->diagnose(
                LogLevel::ERROR,
                'Failed to clear the cache of actor {type}/{id} after its activation failed: {message}',
                [
                    'type' => $reference->getActorType(),
                    'id' => $reference->getActorId(),
                    'message' => $clearing->getMessage(),
                ],
            );
        }

        return $failure;
    }

    /**
     * @return class-string<Actor>
     *
     * @throws NotFound
     */
    private function registeredClass(ActorReference $reference): string
    {
        try {
            return $this->lookUpClass($reference);
        } catch (NotFound|TaskCancelled $passThrough) {
            // A cancellation is the caller's own decision, not a failed lookup
            throw $passThrough;
        } catch (\Throwable $exception) {
            // A host's own `ActorConfig` may fail to look the type up: the actor is not found, as before 011.
            throw $this->notLocated($exception);
        }
    }

    /**
     * @return class-string<Actor>
     *
     * @throws NotFound
     */
    private function lookUpClass(ActorReference $reference): string
    {
        // `ActorConfig` loaded every registered class when it was built, so these checks do not autoload.
        $class = $this->actorConfig->getActorClass($reference->getActorType());
        if ($class === null || !class_exists($class)) {
            throw new NotFound("No actor registered for type '{$reference->getActorType()}'");
        }

        if (!is_subclass_of($class, Actor::class) || !new ReflectionClass($class)->isInstantiable()) {
            throw new NotFound("Actor class '{$class}' is not a valid actor implementation");
        }

        return $class;
    }

    private function notLocated(\Throwable $exception): NotFound
    {
        $this->diagnose(LogLevel::CRITICAL, 'Failed to resolve actor: {message}', [
            'message' => $exception->getMessage(),
        ]);

        return new NotFound('Actor could not be located', previous: $exception);
    }

    /**
     * Logs a failure or warning without letting a throwing logger alter ownership, cleanup, or HTTP status codes.
     *
     * @param array<string, mixed> $context
     */
    private function diagnose(string $level, string $message, array $context): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (\Throwable) { // @mago-expect lint:no-empty-catch-clause — diagnostic logging must never replace outcomes
            // A logger failure has nowhere else to go: logging it would call the same logger.
        }
    }

    private function clearCache(ActorReference $reference): void
    {
        $this->stateManager->getCacheForActor($reference, '')->clearActor(
            $reference->getActorType(),
            $reference->getActorId(),
        );
    }

    /**
     * Sets up the {@see ActorTrait} helpers of a new actor: binds this runtime's handler, unless the object factory
     * already bound one through `init()`, and points them at `$reference`.
     *
     * Only the trait's own `init()` is called. An actor that declares its own `init()`, even one that keeps the trait's
     * method under another name, sets up its helpers itself or through its factory, and the runtime leaves it alone.
     */
    private function initHelpers(Actor $actor, ActorReference $reference): void
    {
        $init = $this->traitInit($actor);
        // The trait's properties belong to the class that uses it, which declares the method.
        $class = $init?->getDeclaringClass();
        if ($init === null || $class === null) {
            return;
        }

        if (!$class->getProperty('actorHandler')->isInitialized($actor)) {
            if ($this->actorHandler === null) {
                return;
            }

            $init->invoke($actor, $this->actorHandler, $reference);
        }
        $class->getProperty('reference')->setValue($actor, $reference);
    }

    /** The {@see ActorTrait} `init()` of `$actor`, or null when it has none or declares its own. */
    private function traitInit(Actor $actor): ?ReflectionMethod
    {
        if (!method_exists($actor, 'init')) {
            return null;
        }

        $init = new ReflectionMethod($actor, 'init');
        $traitInit = new ReflectionMethod(ActorTrait::class, 'init');

        return $init->getFileName() === $traitInit->getFileName()
        && $init->getStartLine() === $traitInit->getStartLine()
            ? $init
            : null;
    }

    /**
     * Calls an actor method with the argument the caller sent.
     *
     * `null` means no argument: a call without a body and a JSON `null` body (what `ActorProxy` sends for a call
     * without arguments) both invoke the method bare. Every other value, including `false` and `''`, is passed on.
     *
     * @throws NotFound When the method is outside the remote interface
     * @throws ReflectionException
     */
    public function doMethod(Actor $actor, string $method, mixed $arg): mixed
    {
        $class = $this->registeredClasses[$actor] ?? $actor::class;
        $name = $this->actorConfig->remoteMethod($class, $method) ?? throw new NotFound(
            "Actor '{$class}' has no method '{$method}'",
        );
        $method = new ReflectionMethod($actor, $name);
        $parameter = $method->getParameters()[0] ?? null;

        // No argument invokes the method bare, unless its one parameter is required and takes null: then null is the
        // argument (a nullable or mixed parameter has no other way to receive one)
        if ($arg === null) {
            return (
                $parameter !== null && !$parameter->isOptional() && $parameter->allowsNull()
                    ? $method->invokeArgs($actor, [$parameter->getName() => null])
                    : $method->invoke($actor)
            );
        }

        if ($parameter === null) {
            return $method->invokeArgs($actor, [$arg]);
        }

        return $method->invokeArgs($actor, [
            $parameter->getName() => Hydrator::resolveFromParameter($parameter, $arg),
        ]);
    }

    /**
     * Deactivates the actor: `onDeactivation()` runs (at most once per live activation generation) and its cache is
     * cleared.
     *
     * A held instance runs deactivation as a turn under its bound inbound reference so writes made by
     * `onDeactivation()` commit before the cache is cleared. An unheld instance on a vacant key holds `Evicting` while
     * `onDeactivation()` and cache clearing run; if another live activation owns the target key, the hook runs on the
     * unheld instance while leaving the live activation and its cache untouched.
     *
     * @throws ActorBusy While the instance's activation or the vacant target key is in an exclusive phase
     */
    public function deactivateActor(Actor $actor, ?string $actorType = null): void
    {
        $fallbackReference = $this->deactivationFallbackReference($actor, $actorType);
        try {
            $decision = $this->ledger->beginDeactivateInstance($actor, $fallbackReference);
        } catch (\JsonException $exception) {
            throw $this->notLocated($exception);
        }
        if ($decision instanceof TurnTicket) {
            $this->executeTurn($decision, static fn(): null => null);

            return;
        }

        if ($decision instanceof EvictTicket) {
            $this->runEvict($decision, $actor);

            return;
        }

        try {
            $actor->onDeactivation();
            $this->ledger->finishUnheldCollision($decision);
        } finally {
            $this->ledger->unwindUnheldCollision($decision);
        }
        if (!$decision->deferredToActivation) {
            $this->keptWhileDeactivating($decision->reference);
        }
    }

    private function deactivationFallbackReference(Actor $actor, ?string $actorType): ActorReference
    {
        $ownedKey = $this->ledger->ownerKeyOf($actor);
        if ($ownedKey !== null) {
            $ownedSlot = $this->ledger->slot($ownedKey);
            if ($ownedSlot === null) {
                throw IllegalStateTransition::of($this->ledger, 'Vacant', 'deactivateActor');
            }

            return $ownedSlot->reference;
        }

        // `getId()` and `getType()` are the actor's own and can wait on a Fiber while an activation binds
        // the instance. `beginDeactivateInstance()` re-checks `$byInstance` first so a newly bound owner wins.
        $declared = ActorReference::get($actor);

        return new ActorReference($declared->getActorId(), $actorType ?? $declared->getActorType());
    }

    private function keptWhileDeactivating(ActorReference $reference): void
    {
        $this->diagnose(
            LogLevel::WARNING,
            'Deactivating actor {type}/{id} outside its active activation; that activation is kept',
            [
                'type' => $reference->getActorType(),
                'id' => $reference->getActorId(),
            ],
        );
    }

    /**
     * The canonical key of a reference. An id or type that is not valid UTF-8 has no key and answers as not found.
     *
     * @throws NotFound
     */
    private function inboundActivationKey(ActorReference $reference): string
    {
        try {
            return KeyLedger::keyOf($reference);
        } catch (\JsonException $exception) {
            throw $this->notLocated($exception);
        }
    }
}
