<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ActivationPhase;
use Dapr\Actors\Internal\ActorActivation;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Helpers\Hydrator;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use WeakMap;

// @mago-expect lint:cyclomatic-complexity — one place decides how a turn ends: commit, deactivate or roll back
// @mago-expect lint:too-many-methods — activation, turns, helper setup and both deactivation entry points share one map
class ActorRuntime
{
    /** @var array<string, ActorActivation> An actor is active exactly while it is in this map */
    private array $activeActors = [];

    /**
     * The references the deactivate callback addressed, per instance, while {@see deactivateActor()} runs for them.
     *
     * @var WeakMap<Actor, array<int, ActorReference>>
     */
    private WeakMap $addressed;

    /**
     * The references an instance's {@see ActorTrait} helpers address, one per activation or turn running on it. An object
     * factory can hand one instance to several activations, so the innermost turn decides.
     *
     * @var WeakMap<Actor, array<int, ActorReference>>
     */
    private WeakMap $helperScopes;

    private int $scopes = 0;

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
        $this->addressed = new WeakMap();
        $this->helperScopes = new WeakMap();
    }

    /** @param callable(Actor): mixed $loan */
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        $activationKey = $this->activationKey($reference);
        $activation = $this->activeActors[$activationKey] ?? $this->activate($activationKey, $reference);

        $activation->enterTurn();
        try {
            // @mago-expect analysis:mixed-assignment — callbacks may return any value, which resolveActor returns unchanged.
            $result = $this->withHelperReference($activation->actor, $activation->reference, $loan);
        } catch (\Throwable $exception) {
            $this->failTurn($activationKey, $activation);
            throw $exception;
        }

        $this->succeedTurn($activationKey, $activation);

        return $result;
    }

    /** A turn that returned ends. Only the outermost turn commits the states. */
    private function succeedTurn(string $activationKey, ActorActivation $activation): void
    {
        if (!$activation->leaveTurn()) {
            return;
        }

        try {
            $this->stateManager->commit($activation->states);
            $this->endOutermostTurn($activationKey, $activation);
        } catch (\Throwable $exception) {
            $this->abandon($activationKey, $activation);
            throw $exception;
        }
    }

    /** @throws NotFound When no valid actor is registered for the type, or building or activating the actor failed */
    private function activate(string $activationKey, ActorReference $reference): ActorActivation
    {
        try {
            $class = $this->actorConfig->getActorClass($reference->getActorType());
            if ($class === null || !class_exists($class)) {
                throw new NotFound("No actor registered for type '{$reference->getActorType()}'");
            }

            if (!is_subclass_of($class, Actor::class) || !new ReflectionClass($class)->isInstantiable()) {
                throw new NotFound("Actor class '{$class}' is not a valid actor implementation");
            }

            $states = $this->stateManager->resolveStates($class, $reference);
            $actor = $this->factory->make($class, [...$states, 'id' => $reference->getActorId()]);
            $this->initHelpers($actor, $reference);
            $this->withHelperReference($actor, $reference, static fn(Actor $actor) => $actor->onActivation());
        } catch (NotFound $e) {
            throw $e;
        } catch (\Throwable $exception) {
            $this->logger->critical('Failed to resolve actor: {message}', ['message' => $exception->getMessage()]);
            throw new NotFound('Actor could not be located', previous: $exception);
        }

        return $this->activeActors[$activationKey] = new ActorActivation($actor, $reference, $states);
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
        if ($activation->leaveTurn()) {
            $this->abandon($activationKey, $activation);

            return;
        }

        // Marked first: a cache that throws while resetting must not leave the enclosing turn thinking all is well.
        $activation->fail();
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
            $this->forget($activationKey, $activation->cacheOwner);
        }
    }

    private function endOutermostTurn(string $activationKey, ActorActivation $activation): void
    {
        if (!$activation->endsWithTheTurn()) {
            $activation->settle();

            return;
        }

        $this->forget($activationKey, $activation->cacheOwner);
    }

    /**
     * Drops the activation, and clears the actor's cache when given the reference that owns it. Clearing comes after the
     * last commit, so nothing can write the cache files again.
     */
    private function forget(string $activationKey, ?ActorReference $clearCacheOf): void
    {
        unset($this->activeActors[$activationKey]);
        if ($clearCacheOf === null) {
            return;
        }

        $this->stateManager->getCacheForActor($clearCacheOf, '')->clearActor(
            $clearCacheOf->getActorType(),
            $clearCacheOf->getActorId(),
        );
    }

    /**
     * Binds this runtime's handler to the {@see ActorTrait} helpers of a new actor, unless the object factory already
     * bound one through `init()`. Which type and id the helpers address is set for each activation and turn by
     * {@see withHelperReference()}.
     *
     * Only the trait's own `init()` is called. An actor that declares its own `init()`, even one that keeps the trait's
     * method under another name, sets up its helpers itself or through its factory, and the runtime leaves it alone.
     */
    private function initHelpers(Actor $actor, ActorReference $reference): void
    {
        $init = $this->traitInit($actor);
        if ($init === null || $this->actorHandler === null) {
            return;
        }

        if (!$init->getDeclaringClass()->getProperty('actorHandler')->isInitialized($actor)) {
            $init->invoke($actor, $this->actorHandler, $reference);
        }
    }

    /**
     * Runs `$run` while the {@see ActorTrait} helpers of `$actor` address `$reference`, the type and id the sidecar
     * called, and afterwards points them back at the enclosing activation or turn on the same instance, if any. An
     * instance whose helpers are not bound, or that set them up itself, is left alone.
     *
     * @template T
     *
     * @param callable(Actor): T $run
     *
     * @return T
     */
    private function withHelperReference(Actor $actor, ActorReference $reference, callable $run): mixed
    {
        $init = $this->traitInit($actor);
        // The trait's properties belong to the class that uses it, which declares the method.
        $class = $init?->getDeclaringClass();
        if ($class === null || !$class->getProperty('actorHandler')->isInitialized($actor)) {
            return $run($actor);
        }

        $property = $class->getProperty('reference');
        $scope = $this->enterScope($this->helperScopes, $actor, $reference);
        $property->setValue($actor, $reference);
        try {
            return $run($actor);
        } finally {
            $enclosing = $this->leaveScope($this->helperScopes, $actor, $scope);
            if ($enclosing !== null) {
                $property->setValue($actor, $enclosing);
            }
        }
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
     * @param WeakMap<Actor, array<int, ActorReference>> $scopes
     *
     * @return int The scope's key, for {@see leaveScope()}
     */
    private function enterScope(WeakMap $scopes, Actor $actor, ActorReference $reference): int
    {
        $key = ++$this->scopes;
        $references = $scopes[$actor] ?? [];
        $references[$key] = $reference;
        $scopes[$actor] = $references;

        return $key;
    }

    /**
     * Removes the scope by its key, not by position: turns that wait on Fibers need not end in the order they began.
     *
     * @param WeakMap<Actor, array<int, ActorReference>> $scopes
     *
     * @return ActorReference|null The innermost scope that remains on `$actor`
     */
    private function leaveScope(WeakMap $scopes, Actor $actor, int $key): ?ActorReference
    {
        $remaining = $scopes[$actor] ?? [];
        unset($remaining[$key]);
        if ($remaining === []) {
            unset($scopes[$actor]);

            return null;
        }

        $scopes[$actor] = $remaining;

        return $remaining[array_key_last($remaining)];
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
     * class registered under several types keeps its other activations and their caches. `$actorType` only picks
     * between activations should a factory have handed the same instance to several. Any other instance has its cache
     * cleared under `$actorType`, or else the type it declares, and the id it reports, unless a different instance is
     * active under that identity when `onDeactivation()` returned: that activation and its cache are left alone.
     *
     * The deactivate callback calls this method too, so a subclass can override it. While the callback runs, the base
     * implementation deactivates the instance under the exact type and id the sidecar addressed, such as `007` for an
     * actor whose `getId()` answers 7, unless `$actorType` names another type.
     */
    public function deactivateActor(Actor $actor, ?string $actorType = null): void
    {
        $addressed = $this->addressed[$actor] ?? [];
        $reference = $addressed === [] ? null : $addressed[array_key_last($addressed)];
        if ($reference !== null && ($actorType === null || $actorType === $reference->getActorType())) {
            $this->deactivateUnder($reference, $actor);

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
     * The reference applies only to `$actor`, and only until this call returns.
     *
     * @internal Called by the deactivate callback with the actor its turn resolved. Use {@see deactivateActor()}.
     */
    final public function deactivateAddressed(ActorReference $reference, Actor $actor): void
    {
        $scope = $this->enterScope($this->addressed, $actor, $reference);
        try {
            $this->deactivateActor($actor, $reference->getActorType());
        } finally {
            $this->leaveScope($this->addressed, $actor, $scope);
        }
    }

    /**
     * Deactivates `$actor` under `$reference`. An `$actor` that is not the instance active there has its cache cleared
     * under `$reference`, unless another instance is active there once `onDeactivation()` returned (it may have
     * activated one): that activation and its cache are kept.
     */
    private function deactivateUnder(ActorReference $reference, Actor $actor): void
    {
        $activationKey = $this->activationKey($reference);
        $activation = $this->activeActors[$activationKey] ?? null;
        if ($activation !== null && $activation->actor === $actor && $activation->phase !== ActivationPhase::Idle) {
            $activation->requestDeactivation();
            $actor->onDeactivation();

            return;
        }

        try {
            $actor->onDeactivation();
        } finally {
            $this->forgetUnlessAnotherIsActive($activationKey, $reference, $actor);
        }
    }

    /** Checked when the deactivation ends, not when it begins: `onDeactivation()` can activate an actor there. */
    private function forgetUnlessAnotherIsActive(string $activationKey, ActorReference $reference, Actor $actor): void
    {
        $live = $this->activeActors[$activationKey] ?? null;
        if ($live === null || $live->actor === $actor) {
            $this->forget($activationKey, $reference);

            return;
        }

        $this->logger->warning('Deactivating an instance of actor {type}/{id} that is not the active one; the active one is kept', [
            'type' => $reference->getActorType(),
            'id' => $reference->getActorId(),
        ]);
    }

    private function activationKey(ActorReference $reference): string
    {
        return json_encode([$reference->getActorType(), $reference->getActorId()], JSON_THROW_ON_ERROR);
    }
}
