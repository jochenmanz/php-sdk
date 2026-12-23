<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Activation;
use Dapr\Actors\Internal\ActivationTicket;
use Dapr\Actors\Internal\Active;
use Dapr\Actors\Internal\CallbackLoan;
use Dapr\Actors\Internal\EvictTicket;
use Dapr\Actors\Internal\KeyLedger;
use Dapr\Actors\Internal\RegisteredClasses;
use Dapr\Actors\Internal\Retention;
use Dapr\Actors\Internal\RuntimeLog;
use Dapr\Actors\Internal\Settlement;
use Dapr\Actors\Internal\TurnTicket;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Helpers\Internal\Hydrator;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ReflectionException;
use ReflectionMethod;

/**
 * Admits calls to actors, runs them as turns and deactivates actors.
 */
// @mago-expect lint:cyclomatic-complexity — one branch per kind of admission, deactivation and method argument
class ActorRuntime
{
    private readonly KeyLedger $ledger;
    private readonly RuntimeLog $log;
    private readonly RegisteredClasses $classes;
    private readonly Settlement $settlement;
    private readonly Activation $activation;

    /**
     * @param ActorHandler|null $actorHandler backs timer and reminder helpers for actors using {@see ActorTrait} when
     *                                        the object factory did not bind them via `init()`. Bound helpers always
     *                                        address the reference passed by the sidecar.
     */
    public function __construct(
        private ActorConfig $actorConfig,
        private ActorStateManager $stateManager,
        ObjectFactory $factory,
        LoggerInterface $logger,
        ?ActorHandler $actorHandler = null,
    ) {
        $this->ledger = new KeyLedger($actorConfig->keepsActive() ? Retention::Keep : Retention::Drop);
        $this->log = new RuntimeLog($logger);
        $this->classes = new RegisteredClasses($actorConfig, $this->log);
        $this->settlement = new Settlement($this->ledger, $stateManager);
        $this->activation = new Activation(
            $this->ledger,
            $this->classes,
            $stateManager,
            $factory,
            $this->settlement,
            $this->log,
            $actorHandler,
        );
    }

    /**
     * Executes `$loan` as a turn on the activation for `$reference`, activating the actor first if needed.
     * Reentrant calls arriving while a turn is active nest within it, and the outermost turn commits. A callback nests only
     * if it carries the reentrancy token of that turn.
     *
     * @param callable(Actor): mixed $loan
     *
     * @throws NotFound when lookup, registration, callback admission, or activation fails (a `NotFound` thrown by
     *                  `$loan` itself propagates unchanged)
     * @throws TaskCancelled when cancelled while `onActivation()` awaits a call (the activation is cleaned up first)
     * @throws ActorBusy while the actor is activating, rolling back a nested turn, committing, clearing cache, or
     *                   evicting, or runs a turn of another call chain; retry once the transition finishes (an `ActorBusy` thrown by `$loan` propagates)
     */
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        $callback = $loan instanceof CallbackLoan ? $loan : null;
        try {
            $key = $this->inboundActivationKey($reference);
            $class = $this->classes->find($reference);
            $this->checkAdmission($key, $class, $callback);
            // A deactivation may overlap a turn: it runs as a nested one.
            $chain = $callback === null || $callback->deactivating ? null : $callback->chain;
            $admitted = $this->ledger->admitTurn($reference, $chain);
            $turnTicket = $admitted instanceof ActivationTicket ? $this->activation->run($class, $admitted) : $admitted;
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
            $this->classes->assertBound($slot->actor(), $class);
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
     * @param callable(Actor): mixed $loan
     */
    private function executeTurn(TurnTicket $ticket, callable $loan): mixed
    {
        try {
            if ($ticket->warnDeferredCollision) {
                $this->log->keptWhileDeactivating($ticket->reference);
            }

            try {
                if ($ticket->isDeactivationTurn && $this->ledger->claimDeactivationHook($ticket)) {
                    $ticket->actor->onDeactivation();
                }

                // @mago-expect analysis:mixed-assignment — callbacks may return any value, which resolveActor returns unchanged
                $result = $loan($ticket->actor);
            } catch (\Throwable $turnError) {
                $this->settlement->leaveFailedTurn($ticket);

                throw $turnError;
            }

            $this->settlement->leaveReturnedTurn($ticket);

            return $result;
        } finally {
            $this->ledger->unwind($ticket);
        }
    }

    private function evict(EvictTicket $ticket, Actor $actor): void
    {
        $hookError = null;
        $clearError = null;
        try {
            try {
                $actor->onDeactivation();
            } catch (\Throwable $error) {
                $hookError = $error;
            }

            try {
                $this->stateManager->clearCache($ticket->reference);
            } catch (\Throwable $error) {
                $clearError = $error;
            }

            $this->ledger->finishClear($ticket, ok: $clearError === null);
        } finally {
            $this->ledger->unwind($ticket);
        }

        // Cancellation takes precedence over the hook failure.
        $failure = $clearError instanceof TaskCancelled ? $clearError : $hookError ?? $clearError;
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Invokes an actor method with the supplied argument.
     *
     * `null` represents no argument (both bodyless calls and JSON `null` from `ActorProxy` invoke the method with no
     * arguments unless the sole parameter is required and nullable). All other values, including `false` and `''`,
     * are passed through.
     *
     * @throws NotFound when the method is not declared on a marked remote interface
     * @throws ReflectionException
     */
    public function doMethod(Actor $actor, string $method, mixed $arg): mixed
    {
        $method = new ReflectionMethod($actor, $this->classes->methodOf($actor, $method));
        $parameter = $method->getParameters()[0] ?? null;

        // Pass null explicitly when the single parameter is required and nullable; otherwise invoke without arguments.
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
     * Deactivates the actors kept in memory, for a sidecar that has forgotten them and will not ask for it. A failure of
     * one is logged.
     *
     * @internal used by the actor worker
     */
    public function deactivateIdleActors(): void
    {
        foreach ($this->ledger->idleActors() as $actor) {
            try {
                $this->deactivateActor($actor);
            } catch (TaskCancelled $cancelled) {
                throw $cancelled;
            } catch (\Throwable $failure) {
                $this->log->log(LogLevel::ERROR, 'An actor could not be deactivated: {message}', [
                    'message' => $failure->getMessage(),
                    'exception' => $failure,
                ]);
            }
        }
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
            throw $this->log->notLocated($exception);
        }
        if ($decision instanceof TurnTicket) {
            $this->executeTurn($decision, static fn(): null => null);

            return;
        }

        if ($decision instanceof EvictTicket) {
            $this->evict($decision, $actor);

            return;
        }

        try {
            $actor->onDeactivation();
            $this->ledger->finishUnheldCollision($decision);
        } finally {
            $this->ledger->unwind($decision);
        }
        if (!$decision->deferredToActivation) {
            $this->log->keptWhileDeactivating($decision->reference);
        }
    }

    private function deactivationFallbackReference(Actor $actor, ?string $actorType): ActorReference
    {
        $holder = $this->ledger->holderOf($actor);
        if ($holder instanceof ActivationTicket) {
            return $holder->reference;
        }

        // `getId()` and `getType()` are user code that may suspend while an activation binds this instance;
        // `beginDeactivateInstance()` checks the holder of the instance again, so any newly bound activation wins.
        $declared = ActorReference::get($actor);

        return new ActorReference($declared->getActorId(), $actorType ?? $declared->getActorType());
    }

    /**
     * Returns the canonical ledger key for `$reference`. Invalid UTF-8 IDs or types are treated as not found.
     *
     * @throws NotFound
     */
    private function inboundActivationKey(ActorReference $reference): string
    {
        try {
            return KeyLedger::keyOf($reference);
        } catch (\JsonException $exception) {
            throw $this->log->notLocated($exception);
        }
    }
}
