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
use ReflectionProperty;

// @mago-expect lint:cyclomatic-complexity — one place decides how a turn ends: commit, deactivate or roll back
// @mago-expect lint:too-many-methods — activation, turns, helper setup and both deactivation entry points share one map
class ActorRuntime
{
    /** @var array<string, ActorActivation> An actor is active exactly while it is in this map */
    private array $activeActors = [];

    /**
     * @param ActorHandler|null $actorHandler Serves the timer and reminder helpers of actors that use
     *                                        {@see ActorTrait}, from `onActivation()` on. Without it, those helpers
     *                                        stay uninitialized as before.
     */
    public function __construct(
        private ActorConfig $actorConfig,
        private ActorStateManager $stateManager,
        private ObjectFactory $factory,
        private LoggerInterface $logger,
        private ?ActorHandler $actorHandler = null,
    ) {}

    /** @param callable(Actor): mixed $loan */
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        try {
            $class = $this->actorConfig->getActorClass($reference->getActorType());
            if ($class === null || !class_exists($class)) {
                throw new NotFound("No actor registered for type '{$reference->getActorType()}'");
            }

            if (!is_subclass_of($class, Actor::class) || !new ReflectionClass($class)->isInstantiable()) {
                throw new NotFound("Actor class '{$class}' is not a valid actor implementation");
            }

            $activationKey = $this->activationKey($reference);
            if (!array_key_exists($activationKey, $this->activeActors)) {
                $states = $this->stateManager->resolveStates($class, $reference);
                $actor = $this->factory->make($class, [...$states, 'id' => $reference->getActorId()]);
                $this->initHelpers($actor, $reference);
                $actor->onActivation();
                $this->activeActors[$activationKey] = new ActorActivation($actor, $reference, $states);
            }
            $activation = $this->activeActors[$activationKey];
        } catch (NotFound $e) {
            throw $e;
        } catch (\Throwable $exception) {
            $this->logger->critical('Failed to resolve actor: {message}', ['message' => $exception->getMessage()]);
            throw new NotFound('Actor could not be located', previous: $exception);
        }

        $activation->enterTurn();
        try {
            // @mago-expect analysis:mixed-assignment — callbacks may return any value, which resolveActor returns unchanged.
            $result = $loan($activation->actor);
        } catch (\Throwable $exception) {
            $this->failTurn($activationKey, $activation);
            throw $exception;
        }

        if ($activation->leaveTurn()) {
            try {
                $this->stateManager->commit($activation->states);
                $this->endOutermostTurn($activationKey, $activation);
            } catch (\Throwable $exception) {
                $this->abandon($activationKey, $activation);
                throw $exception;
            }
        }

        return $result;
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
     * Gives an actor that takes its timer and reminder helpers from {@see ActorTrait} the identity the sidecar
     * addressed, so `onActivation()` can already use them. A handler the object factory bound through `init()` is kept;
     * otherwise the helpers get this runtime's handler.
     *
     * Only the trait's own `init()` is called. An actor that declares its own `init()`, even one that keeps the trait's
     * method under another name, sets up its helpers itself or through its factory, and the runtime leaves it alone.
     */
    private function initHelpers(Actor $actor, ActorReference $reference): void
    {
        if (!method_exists($actor, 'init')) {
            return;
        }

        $init = new ReflectionMethod($actor, 'init');
        $traitInit = new ReflectionMethod(ActorTrait::class, 'init');
        if (
            $init->getFileName() !== $traitInit->getFileName()
            || $init->getStartLine() !== $traitInit->getStartLine()
        ) {
            return;
        }

        // The trait's properties belong to the class that uses it, which declares the method.
        $usingClass = $init->getDeclaringClass()->getName();
        if (new ReflectionProperty($usingClass, 'actorHandler')->isInitialized($actor)) {
            new ReflectionProperty($usingClass, 'reference')->setValue($actor, $reference);

            return;
        }

        if ($this->actorHandler !== null) {
            $init->invoke($actor, $this->actorHandler, $reference);
        }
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
     * active under that identity: that activation and its cache are left alone.
     */
    public function deactivateActor(Actor $actor, ?string $actorType = null): void
    {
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

        if (count($owners) === 1) {
            $this->deactivateAddressed(reset($owners)->reference, $actor);

            return;
        }

        $declared = ActorReference::get($actor);
        $this->deactivateAddressed(
            new ActorReference($declared->getActorId(), $actorType ?? $declared->getActorType()),
            $actor,
        );
    }

    /**
     * Deactivates the actor active under `$reference`, the exact type and id the sidecar addressed: an actor that
     * normalizes its id (`007` to `7`) no longer reports it. An `$actor` that is not the instance active there has its
     * cache cleared under `$reference`, unless another instance is active there: that activation and its cache are kept.
     *
     * @internal Called by the deactivate callback with the actor its turn resolved. Use {@see deactivateActor()}.
     */
    public function deactivateAddressed(ActorReference $reference, Actor $actor): void
    {
        $activationKey = $this->activationKey($reference);
        $activation = $this->activeActors[$activationKey] ?? null;
        if ($activation?->actor === $actor && $activation->phase !== ActivationPhase::Idle) {
            $activation->requestDeactivation();
            $actor->onDeactivation();

            return;
        }

        $collides = $activation !== null && $activation->actor !== $actor;
        if ($collides) {
            $this->logger->warning('Deactivating an instance of actor {type}/{id} that is not the active one; the active one is kept', [
                'type' => $reference->getActorType(),
                'id' => $reference->getActorId(),
            ]);
        }

        try {
            $actor->onDeactivation();
        } finally {
            if (!$collides) {
                $this->forget($activationKey, $reference);
            }
        }
    }

    private function activationKey(ActorReference $reference): string
    {
        return json_encode([$reference->getActorType(), $reference->getActorId()], JSON_THROW_ON_ERROR);
    }
}
