<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ActivationPhase;
use Dapr\Actors\Internal\ActorActivation;
use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\exceptions\Http\NotFound;
use Dapr\exceptions\ObjectCreationFailed;
use Dapr\Helpers\Hydrator;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionException;

// @mago-expect lint:cyclomatic-complexity — one place decides how a turn ends: commit, deactivate or roll back
class ActorRuntime
{
    /** @var array<string, ActorActivation> An actor is active exactly while it is in this map */
    private array $activeActors = [];

    public function __construct(
        private ActorConfig $actorConfig,
        private ActorStateManager $stateManager,
        private ObjectFactory $factory,
        private LoggerInterface $logger,
    ) {}

    /** @param callable(IActor): mixed $loan */
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        try {
            $class = $this->actorConfig->getActorClass($reference->getActorType());
            if ($class === null || !class_exists($class)) {
                throw new NotFound("No actor registered for type '{$reference->getActorType()}'");
            }

            if (!is_subclass_of($class, IActor::class) || !new ReflectionClass($class)->isInstantiable()) {
                throw new NotFound("Actor class '{$class}' is not a valid actor implementation");
            }

            $activationKey = $this->activationKey($reference);
            if (!array_key_exists($activationKey, $this->activeActors)) {
                $states = $this->stateManager->resolveStates($class, $reference);
                $actor = $this->factory->make($class, [...$states, 'id' => $reference->getActorId()]);
                $actor->onActivation();
                $this->activeActors[$activationKey] = new ActorActivation($actor, $states);
            }
            $activation = $this->activeActors[$activationKey];
        } catch (NotFound $e) {
            throw $e;
        } catch (\Throwable $exception) {
            // @infection-ignore-all — logger-only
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
    private function forget(string $activationKey, ?IActorReference $clearCacheOf): void
    {
        unset($this->activeActors[$activationKey]);
        if ($clearCacheOf !== null) {
            $this->clearCache($clearCacheOf);
        }
    }

    private function clearCache(IActorReference $reference): void
    {
        $cache = $this->factory->make($this->actorConfig->getCacheClass(), [
            'reference' => $reference,
            'stateName' => '',
        ]);
        if (!$cache instanceof CacheInterface) {
            throw new ObjectCreationFailed(get_debug_type($cache) . ' is not a ' . CacheInterface::class);
        }
        $cache->clearActor($reference->getActorType(), $reference->getActorId());
    }

    /**
     * Calls an actor method with the argument the caller sent.
     *
     * `null` means no argument: a call without a body and a JSON `null` body (what `ActorProxy` sends for a call
     * without arguments) both invoke the method bare. Every other value, including `false` and `''`, is passed on.
     *
     * @throws ReflectionException
     */
    public function doMethod(IActor $actor, string $method, mixed $arg): mixed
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
     */
    public function deactivateActor(IActor $actor, ?string $actorType = null): void
    {
        $reference = ActorReference::get($actor);
        $activationKey = $this->activationKey(
            new ActorReference((string) $actor->getId(), $actorType ?? $reference->getActorType()),
        );

        $activation = $this->activeActors[$activationKey] ?? null;
        if ($activation !== null && $activation->phase !== ActivationPhase::Idle) {
            $activation->requestDeactivation($reference);
            $actor->onDeactivation();

            return;
        }

        try {
            $actor->onDeactivation();
        } finally {
            $this->forget($activationKey, $reference);
        }
    }

    private function activationKey(ActorReference $reference): string
    {
        return json_encode([$reference->getActorType(), $reference->getActorId()], JSON_THROW_ON_ERROR);
    }
}
