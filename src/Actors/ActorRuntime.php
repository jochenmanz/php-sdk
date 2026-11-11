<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\exceptions\Http\NotFound;
use Dapr\exceptions\ObjectCreationFailed;
use Dapr\Helpers\Hydrator;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionException;

class ActorRuntime
{
    /** @var array<string, array{actor: IActor, states: array<string, ActorState>}> */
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
                $this->activeActors[$activationKey] = ['actor' => $actor, 'states' => $states];
            }
            ['actor' => $actor, 'states' => $states] = $this->activeActors[$activationKey];
        } catch (NotFound $e) {
            throw $e;
        } catch (\Throwable $exception) {
            // @infection-ignore-all — logger-only
            $this->logger->critical('Failed to resolve actor: {message}', ['message' => $exception->getMessage()]);
            throw new NotFound('Actor could not be located', previous: $exception);
        }

        try {
            // @mago-expect analysis:mixed-assignment — callbacks may return any value, which resolveActor returns unchanged.
            $result = $loan($actor);
            $this->stateManager->commit($states);
        } catch (\Throwable $exception) {
            unset($this->activeActors[$activationKey]);
            foreach ($states as $state) {
                $state->rollBack();
            }
            throw $exception;
        }

        return $result;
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

    public function deactivateActor(IActor $actor, ?string $actorType = null): void
    {
        $reference = ActorReference::get($actor);
        $cache = $this->factory->make($this->actorConfig->getCacheClass(), [
            'reference' => $reference,
            'stateName' => '',
        ]);
        if (!$cache instanceof CacheInterface) {
            throw new ObjectCreationFailed(get_debug_type($cache) . ' is not a ' . CacheInterface::class);
        }
        $cache->clearActor($reference->getActorType(), $reference->getActorId());
        $actor->onDeactivation();
        unset(
            $this->activeActors[$this->activationKey(
                new ActorReference((string) $actor->getId(), $actorType ?? $reference->getActorType()),
            )],
        );
    }

    private function activationKey(ActorReference $reference): string
    {
        return json_encode([$reference->getActorType(), $reference->getActorId()], JSON_THROW_ON_ERROR);
    }
}
