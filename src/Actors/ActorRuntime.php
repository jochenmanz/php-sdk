<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ActivationPhase;
use Dapr\Actors\Internal\ActorActivation;
use Dapr\Actors\Internal\HelperReferences;
use Dapr\Actors\Internal\ReferenceScope;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Helpers\Hydrator;
use Psr\Log\LoggerInterface;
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
     * @var array<string, true> Keys that an operation holds while no activation is in the map for them: while the
     *                          actor is built and activated, and while the cache of an instance this runtime does not
     *                          hold is cleared. Both can wait on a Fiber, so turns are refused meanwhile. Only the
     *                          operation that took a key releases it.
     */
    private array $heldKeys = [];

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
     * nests on the instance applies inside that turn, and the addressed reference again once the turn ended. Kept
     * apart from the helper scopes: `onDeactivation()` scopes the helpers to the reference it deactivates, which is not
     * a turn.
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
     * @throws NotFound When no valid actor is registered for the type, or building or activating the actor failed
     * @throws ActorBusy While the actor is being activated, or the outermost turn on the activation commits or ends it,
     *                   before anything runs. Retry the call once that ended. An `ActorBusy` that `$loan` throws, from
     *                   a call to another actor, passes through as its failure.
     */
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        $activationKey = $this->inboundActivationKey($reference);
        $activation = $this->resolveActivation($activationKey, $reference);

        $activation->enterTurn();
        $turn = $this->turns[$activation->actor] ?? new ReferenceScope();
        $this->turns[$activation->actor] = $turn;
        try {
            // @mago-expect analysis:mixed-assignment — callbacks may return any value, which resolveActor returns unchanged.
            $result = $turn->run($activation->reference, fn(): mixed => $this->withHelperReference(
                $activation->actor,
                $activation->reference,
                $loan,
            ));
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
     * @throws ActorBusy
     */
    private function assertAvailable(string $activationKey, ActorReference $reference): void
    {
        $activation = $this->activeActors[$activationKey] ?? null;
        if (array_key_exists($activationKey, $this->heldKeys) || $activation?->admitsTurns() === false) {
            throw new ActorBusy($reference);
        }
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

    /** @throws NotFound|ActorBusy */
    private function resolveActivation(string $activationKey, ActorReference $reference): ActorActivation
    {
        $class = $this->registeredClass($reference);
        $this->assertAvailable($activationKey, $reference);
        $activation = $this->activeActors[$activationKey] ?? null;
        if ($activation !== null) {
            return $activation;
        }

        // The factory, the cache and `onActivation()` can wait on a Fiber. A turn that arrives meanwhile is refused
        // rather than activating a second instance with the same cache.
        $this->heldKeys[$activationKey] = true;
        try {
            $states = $this->stateManager->resolveStates($class, $reference);
            $actor = $this->factory->make($class, [...$states, 'id' => $reference->getActorId()]);
            $this->initHelpers($actor, $reference);
            $this->withHelperReference($actor, $reference, static fn(Actor $actor) => $actor->onActivation());
        } catch (NotFound $e) {
            throw $e;
        } catch (\Throwable $exception) {
            // Also an `ActorBusy` from a call the hook made: the activation failed, it was not refused.
            throw $this->notLocated($exception);
        } finally {
            unset($this->heldKeys[$activationKey]);
        }

        return $this->activeActors[$activationKey] = new ActorActivation($actor, $reference, $states);
    }

    /**
     * @return class-string<Actor>
     *
     * @throws NotFound
     */
    private function registeredClass(ActorReference $reference): string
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
        $this->logger->critical('Failed to resolve actor: {message}', ['message' => $exception->getMessage()]);

        return new NotFound('Actor could not be located', previous: $exception);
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
                $this->clearCache($activation->cacheOwner);
            }
        } finally {
            unset($this->activeActors[$activationKey]);
        }
    }

    /**
     * Clears the cache under the key of an instance this runtime does not hold, while the key is vacant. The key is
     * held meanwhile. If another operation holds it, that operation activates the actor or clears the cache itself.
     */
    private function clearUnheldCache(string $activationKey, ActorReference $reference): void
    {
        if (array_key_exists($activationKey, $this->heldKeys)) {
            return;
        }

        $this->heldKeys[$activationKey] = true;
        try {
            $this->clearCache($reference);
        } finally {
            unset($this->heldKeys[$activationKey]);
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
     * An instance this runtime activated is deactivated under the type and id the sidecar activated it with, so one
     * class registered under several types keeps its other activations and their caches. Called from a turn on the
     * instance, it deactivates the activation of that turn, the innermost one in the current Fiber, unless
     * `$actorType` names another type. Otherwise `$actorType` only picks between activations should a factory have
     * handed the same instance to several. Any other instance has its cache cleared under `$actorType`, or else the
     * type it declares, and the id it reports, unless a different instance is active under that identity when
     * `onDeactivation()` returned: that activation and its cache are left alone.
     *
     * The deactivate callback calls this method too, so a subclass can override it. While the callback runs, the base
     * implementation deactivates the instance under the exact type and id the sidecar addressed, such as `007` for an
     * actor whose `getId()` answers 7, unless `$actorType` names another type. A turn on the instance that the
     * callback nests, say on `7`, deactivates its own activation from inside it.
     *
     * @throws ActorBusy While the actor is being activated, its outermost turn is ending or its cache is being cleared,
     *                   before the hook runs. An instance whose activation retires is refused under the type and id it
     *                   was activated with until its cache is cleared, and is not held by the runtime afterwards.
     */
    public function deactivateActor(Actor $actor, ?string $actorType = null): void
    {
        $turn = ($this->turns[$actor] ?? null)?->current();
        if ($turn !== null && ($actorType === null || $actorType === $turn->getActorType())) {
            $this->deactivateUnder($turn, $actor);

            return;
        }

        $owners = array_filter(
            $this->activeActors,
            static fn(ActorActivation $activation): bool => $activation->actor === $actor,
        );
        if (count($owners) > 1 && $actorType !== null) {
            $owners = array_filter(
                $owners,
                static fn(ActorActivation $activation): bool => $activation->reference->getActorType() === $actorType,
            );
        }

        $owner = count($owners) === 1 ? reset($owners) : null;
        if ($owner !== null) {
            $this->deactivateUnder($owner->reference, $actor);

            return;
        }

        $declared = ActorReference::get($actor);
        $this->deactivateUnder(
            new ActorReference($declared->getActorId(), $actorType ?? $declared->getActorType()),
            $actor,
        );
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
        $scope = $this->turns[$actor] ?? new ReferenceScope();
        $this->turns[$actor] = $scope;
        $scope->run($reference, fn() => $this->deactivateActor($actor, $reference->getActorType()));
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

        try {
            $this->withHelperReference($actor, $reference, $onDeactivation);
        } finally {
            $this->forgetUnlessAnotherIsActive($activationKey, $reference, $activation, $actor);
        }
    }

    /**
     * Checked when the deactivation ends, not when it begins: `onDeactivation()` can start an activation there, even
     * one the factory hands the same instance, so the activation is compared and not only its instance.
     *
     * The activation found idle at first may run a turn by then, begun in another Fiber while `onDeactivation()` waited.
     * Dropping it now would clear the cache before that turn commits, and its commit would write the cache again. The
     * deactivation is requested instead, so it happens after that turn's outermost commit, as for a deactivation asked
     * for inside a turn. The hook already ran and does not run again. When another deactivation already retires it, that
     * one owns the cleanup, and this one leaves it alone.
     */
    private function forgetUnlessAnotherIsActive(
        string $activationKey,
        ActorReference $reference,
        ?ActorActivation $before,
        Actor $actor,
    ): void {
        $live = $this->activeActors[$activationKey] ?? null;
        if ($live === null) {
            $this->clearUnheldCache($activationKey, $reference);

            return;
        }

        if ($live === $before && $live->actor === $actor) {
            match ($live->phase) {
                ActivationPhase::Idle => $this->retire($activationKey, $live),
                // Another deactivation retires it meanwhile, and that one clears the cache.
                ActivationPhase::Retiring => null,
                default => $live->requestDeactivation(),
            };

            return;
        }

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
