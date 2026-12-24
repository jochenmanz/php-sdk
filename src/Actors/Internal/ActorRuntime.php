<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ObjectFactory;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Helpers\Internal\Hydrator;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ReflectionException;
use ReflectionMethod;

/**
 * Admits calls to actors, runs them as turns and deactivates actors.
 *
 * @internal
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
     * @param ActorHandler $actorHandler backs the state of the actors, and their timers and reminders when the object factory
     *                                   did not bind these via `init()`
     */
    public function __construct(
        ActorConfig $actorConfig,
        ObjectFactory $factory,
        LoggerInterface $logger,
        ActorHandler $actorHandler,
    ) {
        $this->ledger = new KeyLedger($actorConfig->keepsActive() ? Retention::Keep : Retention::Drop);
        $this->log = new RuntimeLog($logger);
        $this->classes = new RegisteredClasses($actorConfig);
        $this->settlement = new Settlement($this->ledger, $this->log);
        $this->activation = new Activation($this->ledger, $this->classes, $factory, $this->log, $actorHandler);
    }

    /**
     * Executes `$loan` as a turn on the activation for `$reference`, activating the actor first if needed.
     * Reentrant calls arriving while a turn is active nest within it, and the outermost turn commits. One that is still
     * running after that commits for itself. A callback nests only if it carries the reentrancy token of the outermost turn.
     *
     * @param callable(Actor): mixed $loan
     *
     * @throws NotFound when lookup, registration, callback admission, or activation fails (a `NotFound` thrown by
     *                  `$loan` itself propagates unchanged)
     * @throws TaskCancelled when cancelled while `onActivation()` awaits a call (the activation is dropped first)
     * @throws ActorBusy while the actor is activating, rolling back a nested turn or committing, or runs a turn of another call chain; retry once the transition finishes (an `ActorBusy` thrown by `$loan` propagates)
     */
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        $callback = $loan instanceof CallbackLoan ? $loan : null;
        try {
            $this->assertAddressable($reference);
            $class = $this->classes->find($reference);
            $this->checkAdmission($class, $callback);
            // A deactivation may overlap a turn: it runs as a nested one.
            $chain = $callback === null || $callback->deactivating ? null : $callback->chain;
            $admitted = $this->ledger->admitTurn($reference, $chain, $callback?->outgoingCalls);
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
    private function checkAdmission(string $class, ?CallbackLoan $callback): void
    {
        if ($callback?->deactivating) {
            return;
        }

        if (
            $callback !== null
            && $callback->method !== null
            && $this->classes->remoteMethod($class, $callback->method) === null
        ) {
            throw new NotFound("Actor '{$callback->reference->actorType}' has no method '{$callback->method}'");
        }
    }

    /**
     * @param callable(Actor): mixed $loan
     */
    private function executeTurn(TurnTicket $ticket, callable $loan): mixed
    {
        try {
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
     * Deactivates the actor: `onDeactivation()` runs (at most once per live activation).
     *
     * It runs as a turn under the reference of the activation, so writes made by `onDeactivation()` are committed.
     *
     * @throws ActorBusy While the activation is in an exclusive phase
     */
    public function deactivateActor(Actor $actor): void
    {
        $ticket = $this->ledger->beginDeactivateInstance($actor);
        if ($ticket !== null) {
            $this->executeTurn($ticket, static fn(): null => null);
        }
    }

    /**
     * Invalid UTF-8 IDs or types are treated as not found.
     *
     * @throws NotFound
     */
    private function assertAddressable(ActorReference $reference): void
    {
        try {
            KeyLedger::keyOf($reference);
        } catch (\JsonException $exception) {
            throw $this->log->notLocated($exception, $reference);
        }
    }
}
