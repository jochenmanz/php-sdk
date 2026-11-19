<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ActivationPhase;
use Dapr\Actors\Internal\ActivationReservation;
use Dapr\Actors\Internal\ActorActivation;
use Dapr\Actors\Internal\CallbackLoan;
use Dapr\Actors\Internal\HelperReferences;
use Dapr\Actors\Internal\PendingClearing;
use Dapr\Actors\Internal\PendingDeactivation;
use Dapr\Actors\Internal\ReferenceScope;
use Dapr\Actors\Internal\ReservedCache;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Helpers\Hydrator;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use WeakMap;

// @mago-expect lint:cyclomatic-complexity — one place decides how a turn ends: commit, deactivate or roll back
// @mago-expect lint:kan-defect — follows from that: admission, turn end and retirement guard one map of activations
// @mago-expect lint:too-many-methods — activation, turns, helper setup and both deactivation entry points share one map
class ActorRuntime
{
    /**
     * @var array<string, ActorActivation> An actor is active exactly while it is in this map. A retiring activation
     *                                     stays until its cache is cleared, refusing turns, so no replacement writes
     *                                     cache files that the clearing removes.
     */
    private array $activeActors = [];

    /**
     * @var array<string, ActivationReservation> Keys whose actor is built and activated, which can wait on a Fiber.
     *                                           Turns and deactivations of the key are refused meanwhile.
     */
    private array $activating = [];

    /**
     * @var array<string, true> Keys whose cache is cleared while no activation holds them, for an instance this runtime
     *                          does not hold. Clearing can wait on a Fiber, so turns are refused meanwhile.
     */
    private array $evicting = [];

    /**
     * @var array<string, array<int, PendingDeactivation>> The deactivations that run `onDeactivation()` outside a turn,
     *                                                      per key, while they run. Clearing a key's cache claims them.
     */
    private array $pendingDeactivations = [];

    /**
     * The scope an instance's {@see ActorTrait} helpers take their reference from, for each instance whose helpers this
     * runtime set up. An object factory can hand one instance to several activations, so each activation and turn
     * running on it sets the reference for its own Fiber.
     *
     * @var WeakMap<Actor, ReferenceScope>
     */
    private WeakMap $helperScopes;

    /**
     * The reference of the turn running on an instance, per instance and per Fiber, so that {@see deactivateActor()}
     * on an instance one factory handed to several activations deactivates the one whose turn calls it. The deactivate
     * callback enters the exact reference it addressed here too, see {@see deactivateAddressed()}, so a turn that it
     * nests on the instance applies inside that turn, and the addressed reference again once the turn ended. So does
     * `onActivation()`, for the key the instance is being activated under. Kept apart from the helper scopes:
     * `onDeactivation()` scopes the helpers to the reference it deactivates, which is not a turn.
     *
     * @var WeakMap<Actor, ReferenceScope>
     */
    private WeakMap $turns;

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
        $this->helperScopes = new WeakMap();
        $this->turns = new WeakMap();
    }

    /**
     * Runs `$loan` as a turn on the activation of `$reference`, activating the actor first if needed. Turns that begin
     * while another runs, such as reentrant calls, nest in it, and the outermost one commits.
     *
     * @param callable(Actor): mixed $loan
     *
     * @throws NotFound When no valid actor is registered for the type, the configuration failed to look it up, or
     *                  building or activating the actor failed
     * @throws ActorBusy While the actor is being activated, or the outermost turn on the activation commits or ends it,
     *                   before anything runs. Retry the call once that ended. An `ActorBusy` that `$loan` throws, from
     *                   a call to another actor, passes through as its failure.
     */
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        $activationKey = $this->inboundActivationKey($reference);
        $activation = $this->resolveActivation($activationKey, $reference, $loan);

        $activation->enterTurn();
        try {
            // @mago-expect analysis:mixed-assignment — callbacks may return any value, which resolveActor returns unchanged.
            $result = $this->turnScope($activation->actor)->run(
                $activation->reference,
                fn(): mixed => $this->withHelperReference($activation->actor, $activation->reference, $loan),
            );
        } catch (\Throwable $exception) {
            $this->failTurn($activationKey, $activation);
            throw $exception;
        }

        $this->succeedTurn($activationKey, $activation);

        return $result;
    }

    /**
     * Refuses a turn or a deactivation that cannot start now. A synchronous call cannot wait for the Fiber that its
     * host runs.
     *
     * @param callable|null $loan The loan of a turn. When it is the actor callback's, it records this very refusal, so
     *                            the callback can tell it from any other `ActorBusy`, see {@see CallbackLoan}.
     *
     * @throws ActorBusy
     */
    private function assertAvailable(string $activationKey, ActorReference $reference, ?callable $loan = null): void
    {
        $activation = $this->activeActors[$activationKey] ?? null;
        if (
            !array_key_exists($activationKey, $this->activating)
            && !array_key_exists($activationKey, $this->evicting)
            && $activation?->admitsTurns() !== false
        ) {
            return;
        }

        $busy = new ActorBusy($reference);
        if ($loan instanceof CallbackLoan) {
            $loan->refuse($reference, $busy);
        }

        throw $busy;
    }

    /** The turn scope of `$actor`, see {@see $turns}. */
    private function turnScope(Actor $actor): ReferenceScope
    {
        return $this->turns[$actor] ??= new ReferenceScope();
    }

    /** A turn that returned ends. Only the outermost turn commits the states. */
    private function succeedTurn(string $activationKey, ActorActivation $activation): void
    {
        if (!$activation->leaveTurn()) {
            return;
        }

        try {
            $this->stateManager->commit($activation->states);
        } catch (\Throwable $exception) {
            $activation->fail();
            $this->abandon($activationKey, $activation);
            throw $exception;
        }

        // The sidecar holds the writes now. A cache that cannot be cleared from here on fails the call, but nothing is
        // rolled back and the activation is not dropped a second time.
        $this->endOutermostTurn($activationKey, $activation);
    }

    /**
     * @param callable(Actor): mixed $loan
     *
     * @throws NotFound|ActorBusy
     */
    private function resolveActivation(
        string $activationKey,
        ActorReference $reference,
        callable $loan,
    ): ActorActivation {
        $class = $this->registeredClass($reference);
        $this->assertAvailable($activationKey, $reference, $loan);
        $activation = $this->activeActors[$activationKey] ?? null;
        if ($activation !== null) {
            return $activation;
        }

        // The factory, the cache and `onActivation()` can wait on a Fiber. A turn that arrives meanwhile is refused
        // rather than activating a second instance with the same cache.
        $reservation = new ActivationReservation($reference);
        $this->activating[$activationKey] = $reservation;
        try {
            $activation = $this->activate($class, $reservation);
        } catch (\Throwable $exception) {
            // Neither step throws. The clearing runs while the key is still reserved, so no turn reads the stale cache;
            // the failure is logged once the key is released, so a deactivation that ends while the logger waits finds
            // the key vacant and clears it itself.
            $clearing = $this->clearAfterFailedActivation($activationKey, $reservation);
            unset($this->activating[$activationKey]);

            throw $this->activationFailed($reservation->reference, $exception, $clearing);
        }
        unset($this->activating[$activationKey]);

        return $this->activeActors[$activationKey] = $activation;
    }

    /**
     * Builds the actor of the reserved key and runs `onActivation()`.
     *
     * @param class-string<Actor> $class
     */
    private function activate(string $class, ActivationReservation $reservation): ActorActivation
    {
        $reference = $reservation->reference;
        $states = $this->stateManager->resolveStates($class, $reference);
        $actor = $this->factory->make($class, [...$states, 'id' => $reference->getActorId()]);
        // From here on, a deactivation of the instance finds the key it is activated under, in any Fiber, and the hook
        // runs as the innermost turn on the instance in this one.
        $reservation->hold($actor);
        $this->initHelpers($actor, $reference);
        $this->turnScope($actor)->run($reference, fn(): mixed => $this->withHelperReference(
            $actor,
            $reference,
            static fn(Actor $actor) => $actor->onActivation(),
        ));
        if ($reservation->cache === ReservedCache::ClearedIfActivationFails) {
            $this->keptWhileDeactivating($reference);
        }

        return new ActorActivation($actor, $reference, $states);
    }

    /**
     * A deactivation that ended during the failed activation and left the key's cache to it has it cleared now, once,
     * for every such deactivation. Returns what the clearing threw instead of throwing it: the activation's own failure
     * is what the call reports.
     */
    private function clearAfterFailedActivation(string $activationKey, ActivationReservation $reservation): ?\Throwable
    {
        if ($reservation->cache !== ReservedCache::ClearedIfActivationFails) {
            return null;
        }

        try {
            $this->clearCacheOf($activationKey, $reservation->reference);
        } catch (\Throwable $clearing) {
            return $clearing;
        }

        return null;
    }

    /**
     * The activation failed, also with an `ActorBusy` from a call the hook made: it was not refused. The call reports
     * this `NotFound`, with the root error as its cause, whatever the logger does.
     */
    private function activationFailed(ActorReference $reference, \Throwable $exception, ?\Throwable $clearing): NotFound
    {
        $failure = $exception instanceof NotFound ? $exception : $this->notLocated($exception);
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
        } catch (NotFound $notFound) {
            throw $notFound;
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
     * Logs a failure that the call reports anyway. A logger that throws, for example because it called a busy actor,
     * must not replace that failure, so what it throws is dropped.
     *
     * @param array<string, mixed> $context
     */
    private function diagnose(string $level, string $message, array $context): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (\Throwable) { // @mago-expect lint:no-empty-catch-clause — the failure being logged is what the caller gets
            // A logger failure has nowhere else to go: logging it would call the same logger.
        }
    }

    /**
     * A turn that failed ends, and every state rolls back. An outermost turn also discards the activation: the instance
     * is dropped, and a deactivation that was requested still happens.
     *
     * A nested turn leaves the activation in place until the enclosing turn ends. That turn may catch the failure and
     * carry on with the same instance, and a replacement activated meanwhile would share its cache files. The enclosing
     * turn commits only what it writes after the failure, and the activation is dropped once it has.
     */
    private function failTurn(string $activationKey, ActorActivation $activation): void
    {
        // Marked first: a cache that throws while resetting must not leave the enclosing turn thinking all is well.
        $activation->fail();
        if ($activation->leaveTurn()) {
            $this->abandon($activationKey, $activation);

            return;
        }

        $activation->rollBack();
    }

    /**
     * Discards the activation after a failed outermost turn or a commit that failed: its states roll back, the
     * instance is dropped, and a deactivation that was requested still happens.
     */
    private function abandon(string $activationKey, ActorActivation $activation): void
    {
        try {
            $activation->rollBack();
        } finally {
            $this->retire($activationKey, $activation);
        }
    }

    private function endOutermostTurn(string $activationKey, ActorActivation $activation): void
    {
        if ($activation->phase === ActivationPhase::Committing) {
            $activation->settle();

            return;
        }

        $this->retire($activationKey, $activation);
    }

    /**
     * Drops the activation, after clearing its cache if a deactivation was requested. Clearing comes after the last
     * commit, so nothing can write the cache files again. The activation stays in the map, refusing turns and
     * deactivations, until the clearing ended. So no replacement can take the key meanwhile, and the operation that
     * retires the activation is the only one that clears its cache and removes it: retiring it twice is refused.
     */
    private function retire(string $activationKey, ActorActivation $activation): void
    {
        $activation->retire();
        try {
            if ($activation->cacheOwner !== null) {
                $this->clearCacheOf($activationKey, $activation->cacheOwner);
            }
        } finally {
            unset($this->activeActors[$activationKey]);
        }
    }

    /**
     * Clears the cache of a vacant key, for a deactivation of an instance this runtime does not hold or no longer holds.
     * The key refuses turns and deactivations meanwhile, and the deactivations of it that still run leave it alone.
     */
    private function clearVacantCache(string $activationKey, ActorReference $reference): void
    {
        $this->evicting[$activationKey] = true;
        try {
            $this->clearCacheOf($activationKey, $reference);
        } finally {
            unset($this->evicting[$activationKey]);
        }
    }

    /**
     * Clears the cache of `$reference`, whose key is `$activationKey`. The deactivations of the key that run their hook
     * are claimed first: this clearing is theirs too, and whatever the key holds after it belongs to a later activation.
     * When the clearing fails, the operation that clears reports it to its own caller, and they still leave the key
     * alone: the clearing is attempted once.
     */
    private function clearCacheOf(string $activationKey, ActorReference $reference): void
    {
        foreach ($this->pendingDeactivations[$activationKey] ?? [] as $pending) {
            $pending->claim();
        }
        $this->clearCache($reference);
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
     * already bound one through `init()`, and points them at `$reference`. From then on, the helpers address the
     * activation or turn running in the current Fiber, see {@see withHelperReference()}, and otherwise the reference of
     * the latest activation.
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

        // An instance the factory hands out again keeps its scope: turns of earlier activations may still run on it.
        // The scope is held by the instance's identity, not in a property, so a clone of the instance gets its own.
        $this->helperScopes[$actor] = HelperReferences::scopeOf($actor);
    }

    /**
     * Runs `$run` while the {@see ActorTrait} helpers of `$actor` address `$reference` in the current Fiber. Enclosing
     * activations and turns, and those in other Fibers, keep their own reference. An instance whose helpers this runtime
     * did not set up is left alone.
     *
     * @template T
     *
     * @param callable(Actor): T $run
     *
     * @return T
     */
    private function withHelperReference(Actor $actor, ActorReference $reference, callable $run): mixed
    {
        $scope = $this->helperScopes[$actor] ?? null;

        return $scope === null ? $run($actor) : $scope->run($reference, static fn(): mixed => $run($actor));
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
     * @throws ReflectionException
     */
    public function doMethod(Actor $actor, string $method, mixed $arg): mixed
    {
        $reflection = new ReflectionClass($actor);
        $method = $reflection->getMethod($method);

        if ($arg === null) {
            return $method->invoke($actor);
        }

        $parameter = $method->getParameters()[0] ?? null;
        if ($parameter === null) {
            return $method->invokeArgs($actor, [$arg]);
        }

        return $method->invokeArgs($actor, [
            $parameter->getName() => Hydrator::resolveFromParameter($parameter, $arg),
        ]);
    }

    /**
     * Deactivates the actor: `onDeactivation()` runs and its cache is cleared.
     *
     * Called from inside a turn (the deactivate callback is one), the cache is cleared after that turn committed, so
     * the writes of `onDeactivation()` are saved and no flush can bring the cache files back. Called outside a turn,
     * the actor is dropped and its cache cleared at once.
     *
     * An `onDeactivation()` that throws does not keep the actor or its cache alive: the deactivation was already
     * requested, so the failed turn still clears the cache, and outside a turn the actor is dropped all the same.
     *
     * An instance this runtime activated, or is activating, is deactivated under the type and id the sidecar activated
     * it with, so one class registered under several types keeps its other activations and their caches. Called from a
     * turn on the instance, or from its `onActivation()`, it deactivates the activation of that turn, the innermost one
     * in the current Fiber, unless `$actorType` names another type. Otherwise `$actorType` picks between the activations
     * that hold the instance, should a factory have handed it to several. Any other instance has its cache cleared under
     * `$actorType`, or else the type it declares, and the id it reports, unless a different instance is active under
     * that identity when `onDeactivation()` returned: that activation and its cache are left alone. An activation that
     * takes the instance while `getId()` or `getType()` runs is its owner from then on, and is addressed instead.
     *
     * The deactivate callback calls this method too, so a subclass can override it. While the callback runs, the base
     * implementation deactivates the instance under the exact type and id the sidecar addressed, such as `007` for an
     * actor whose `getId()` answers 7, unless `$actorType` names another type. A turn on the instance that the
     * callback nests, say on `7`, deactivates its own activation from inside it.
     *
     * @throws ActorBusy While the actor is being activated, its outermost turn is ending or its cache is being cleared,
     *                   before the hook runs. An instance whose activation retires is refused under the type and id it
     *                   was activated with until its cache is cleared, and is not held by the runtime afterwards.
     * @throws IllegalStateTransition When several activations hold the instance, outside a turn on it, and `$actorType`
     *                                does not pick exactly one, before the hook runs, also when it names a type none of
     *                                them has, such as the declared one. A retiring activation still holds it.
     */
    public function deactivateActor(Actor $actor, ?string $actorType = null): void
    {
        $turn = ($this->turns[$actor] ?? null)?->current();
        if ($turn !== null && ($actorType === null || $actorType === $turn->getActorType())) {
            $this->deactivateUnder($turn, $actor);

            return;
        }

        $owner = $this->ownerOf($actor, $actorType);
        if ($owner === null) {
            // `getId()` and `getType()` are the actor's own and can wait on a Fiber, while an activation takes the
            // instance. Its owner, if it has one by now, is addressed as it would have been at the start.
            $declared = ActorReference::get($actor);
            $owner = $this->ownerOf($actor, $actorType) ?? new ActorReference(
                $declared->getActorId(),
                $actorType ?? $declared->getActorType(),
            );
        }

        $this->deactivateUnder($owner, $actor);
    }

    /**
     * The reference under which this runtime holds `$actor`, or null when it does not hold it. The holders are its
     * activations, retiring ones included, and the keys it is being activated under once the factory produced it. A
     * single holder is the owner whatever `$actorType` names. Of several, `$actorType` must pick exactly one.
     *
     * @throws IllegalStateTransition When several hold it and `$actorType` picks none of them, or more than one
     */
    private function ownerOf(Actor $actor, ?string $actorType): ?ActorReference
    {
        $owners = [];
        foreach ([...array_values($this->activeActors), ...array_values($this->activating)] as $holder) {
            $instance = $holder instanceof ActorActivation ? $holder->actor : $holder->instance;
            if ($instance === $actor) {
                $owners[] = $holder->reference;
            }
        }
        if (count($owners) <= 1) {
            return $owners[0] ?? null;
        }

        $picked = array_values(array_filter(
            $owners,
            static fn(ActorReference $owner): bool => $owner->getActorType() === $actorType,
        ));
        if (count($picked) === 1) {
            return $picked[0];
        }

        throw new IllegalStateTransition(sprintf(
            'Actor instance %s is held by several activations (%s); name the actor type of one to deactivate',
            $actor::class,
            implode(', ', array_map(
                static fn(ActorReference $owner): string => "{$owner->getActorType()}/{$owner->getActorId()}",
                $owners,
            )),
        ));
    }

    /**
     * Calls {@see deactivateActor()}, an override included, while the base implementation knows `$reference`, the
     * exact type and id the sidecar addressed: an actor that normalizes its id (`007` to `7`) no longer reports it.
     * The reference is entered as the innermost turn on `$actor`: it applies only to `$actor`, only in the current
     * Fiber, and only until this call returns or throws, so callbacks that overlap on one instance, such as an override
     * that waits on a Fiber, each keep their own. A turn the override nests on the instance applies inside that turn.
     *
     * @internal Called by the deactivate callback with the actor its turn resolved. Use {@see deactivateActor()}.
     */
    final public function deactivateAddressed(ActorReference $reference, Actor $actor): void
    {
        $this->turnScope($actor)->run($reference, fn() => $this->deactivateActor($actor, $reference->getActorType()));
    }

    /**
     * Deactivates `$actor` under `$reference`, with its helpers addressing `$reference` while `onDeactivation()` runs.
     * An `$actor` that is not the instance active there has its cache cleared under `$reference`, unless an activation
     * other than the one found there at first is active once `onDeactivation()` returned (it may have started one):
     * that activation and its cache are kept.
     */
    private function deactivateUnder(ActorReference $reference, Actor $actor): void
    {
        $activationKey = $this->activationKey($reference);
        $this->assertAvailable($activationKey, $reference);
        $activation = $this->activeActors[$activationKey] ?? null;
        $onDeactivation = static fn(Actor $actor) => $actor->onDeactivation();
        if ($activation !== null && $activation->actor === $actor && $activation->phase !== ActivationPhase::Idle) {
            $activation->requestDeactivation();
            $this->withHelperReference($actor, $reference, $onDeactivation);

            return;
        }

        $this->whilePending($activationKey, function (PendingDeactivation $pending) use (
            $activationKey,
            $reference,
            $activation,
            $actor,
            $onDeactivation,
        ): void {
            try {
                $this->withHelperReference($actor, $reference, $onDeactivation);
            } finally {
                $this->forgetUnlessAnotherIsActive($activationKey, $reference, $activation, $actor, $pending);
            }
        });
    }

    /**
     * Runs a deactivation of `$activationKey` as pending, see {@see PendingDeactivation}. It is registered before the
     * hook can wait, so whatever clears the key's cache meanwhile claims it, and completed and removed when it ended.
     *
     * @param callable(PendingDeactivation): void $deactivation
     */
    private function whilePending(string $activationKey, callable $deactivation): void
    {
        $pending = new PendingDeactivation();
        $id = spl_object_id($pending);
        $this->pendingDeactivations[$activationKey][$id] = $pending;
        try {
            $deactivation($pending);
        } finally {
            $pending->complete();
            unset($this->pendingDeactivations[$activationKey][$id]);
            if ($this->pendingDeactivations[$activationKey] === []) {
                unset($this->pendingDeactivations[$activationKey]);
            }
        }
    }

    /**
     * Checked when the deactivation ends, not when it begins: `onDeactivation()` can start an activation there, even
     * one the factory hands the same instance, so the activation is compared and not only its instance.
     *
     * When another operation cleared the key's cache since the hook began, such as an overlapping deactivation of the
     * same activation or of the vacant key, this one did its part, and the key is left alone.
     *
     * The activation found idle at first may run a turn by then, begun in another Fiber while `onDeactivation()` waited.
     * Dropping it now would clear the cache before that turn commits, and its commit would write the cache again. The
     * deactivation is requested instead, so it happens after that turn's outermost commit, as for a deactivation asked
     * for inside a turn. The hook already ran and does not run again.
     *
     * A vacant key that is being activated meanwhile keeps its cache if that activation succeeds, as any activation
     * started during the hook does, and has it cleared if the activation fails.
     */
    private function forgetUnlessAnotherIsActive(
        string $activationKey,
        ActorReference $reference,
        ?ActorActivation $before,
        Actor $actor,
        PendingDeactivation $pending,
    ): void {
        if ($pending->clearing === PendingClearing::Claimed) {
            return;
        }

        $live = $this->activeActors[$activationKey] ?? null;
        if ($live === null) {
            $reservation = $this->activating[$activationKey] ?? null;
            if ($reservation !== null) {
                $reservation->deferEviction();

                return;
            }

            $this->clearVacantCache($activationKey, $reference);

            return;
        }

        if ($live === $before && $live->actor === $actor) {
            match ($live->phase) {
                ActivationPhase::Idle => $this->retire($activationKey, $live),
                // Retiring without a cache to clear: nothing is left to do.
                ActivationPhase::Retiring => null,
                default => $live->requestDeactivation(),
            };

            return;
        }

        $this->keptWhileDeactivating($reference);
    }

    private function keptWhileDeactivating(ActorReference $reference): void
    {
        $this->logger->warning('Deactivating actor {type}/{id} outside its active activation; that activation is kept', [
            'type' => $reference->getActorType(),
            'id' => $reference->getActorId(),
        ]);
    }

    /**
     * The activation key of a reference a callback addressed. An id that is not valid UTF-8, such as `%FF` decoded,
     * has no key, and the actor answers as not found, before anything is activated or sent to the sidecar.
     *
     * @throws NotFound
     */
    private function inboundActivationKey(ActorReference $reference): string
    {
        try {
            return $this->activationKey($reference);
        } catch (\JsonException $exception) {
            throw $this->notLocated($exception);
        }
    }

    private function activationKey(ActorReference $reference): string
    {
        return json_encode([$reference->getActorType(), $reference->getActorId()], JSON_THROW_ON_ERROR);
    }
}
