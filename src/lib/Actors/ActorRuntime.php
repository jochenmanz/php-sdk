<?php

declare(strict_types=1);


namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\Client\DaprClient;
use Dapr\exceptions\DaprException;
use Dapr\exceptions\Http\NotFound;
use Dapr\exceptions\SaveStateFailure;
use DI\DependencyException;
use DI\FactoryInterface;
use DI\NotFoundException;
use Exception;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;

/**
 * Class ActorRuntime
 *
 * Handles activating, method calls, and deactivating actors.
 *
 * @package Dapr\Actors
 */
class ActorRuntime
{
    public function __construct(
        protected ActorConfig $actorConfig,
        protected ActorRuntimeConfiguration $actorRuntimeConfiguration,
        protected FactoryInterface $factory,
        protected ContainerInterface $container,
        protected DaprClient $client,
    ) {}

    /**
     * Call a method on the actor
     *
     * @param IActor $actor The actor to call the method on
     * @param string $method The method to call
     * @param mixed $arg The argument to pass to the method
     *
     * @return mixed The result from the actor
     * @throws ReflectionException
     */
    public function doMethod(IActor $actor, string $method, mixed $arg): mixed
    {
        $reflection = new ReflectionClass($actor);
        $method = $reflection->getMethod($method);
        if ($arg === null || $arg === '' || $arg === false) {
            return $method->invoke($actor);
        }

        $parameter = $method->getParameters()[0] ?? null;
        if ($parameter === null) {
            return $method->invokeArgs($actor, [$arg]);
        }

        return $method->invokeArgs($actor, [
            $parameter->getName() => $this->client->deserializer->detectFromParameter($parameter, $arg),
        ]);
    }

    public function deactivateActor(IActor $actor, string $daprType): void
    {
        $id = $actor->getId();
        $activationTracker = hash('sha256', $daprType . $id);
        $activationTracker =
            rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'dapr_' . $activationTracker;

        $isActivated = file_exists($activationTracker);

        if ($isActivated) {
            unlink($activationTracker);
            $actor->onDeactivation();
            FileCache::clearActor($daprType, $actor->getId());
        }
    }

    /**
     * Resolve an actor, then calls your callback with the actor before committing any state changes
     *
     * @param ActorReference $reference
     * @param callable $loan A callback that takes an IActor
     *
     * @return mixed The result of you callback
     * @throws NotFound
     * @throws SaveStateFailure
     */
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        try {
            $reflection = $this->locateActor($reference);
            $this->validateActor($reflection);
            $states = $this->getStates($reflection, $reference, $this->client);
            $actor = $this->getActor($reflection, $reference, $states);

            // @codeCoverageIgnoreStart
        } catch (Exception $exception) {
            throw new NotFound('Actor could not be located', previous: $exception);
        }
        // @codeCoverageIgnoreEnd
        $result = $loan($actor);

        try {
            $this->commit($states);

            // @codeCoverageIgnoreStart
        } catch (DependencyException|DaprException|NotFoundException $e) {
            throw new SaveStateFailure('Failed to commit actor state', previous: $e);
        }

        // @codeCoverageIgnoreEnd

        return $result;
    }

    /**
     * Locates an actor implementation
     *
     * @param ActorReference $reference The actor reference
     * @return ReflectionClass
     * @throws NotFound
     * @throws ReflectionException
     */
    protected function locateActor(ActorReference $reference): ReflectionClass
    {
        $type = $this->actorConfig->getActorTypeFromDaprType($reference->getActorType());
        if (!class_exists($type)) {
            // @codeCoverageIgnoreStart
            $this->client->logger->critical('Unable to locate an actor for {t}', ['t' => $type]);
            throw new NotFound();

            // @codeCoverageIgnoreEnd
        }

        return new ReflectionClass($type);
    }

    /**
     * @param ReflectionClass $reflection
     *
     * @return bool
     * @throws NotFound
     */
    protected function validateActor(ReflectionClass $reflection): bool
    {
        if (
            $reflection->implementsInterface(\Dapr\Actors\IActor::class)
            && $reflection->isInstantiable()
            && $reflection->isUserDefined()
        ) {
            return true;
        }

        // @codeCoverageIgnoreStart
        $this->client->logger->critical('Actor does not implement the IActor interface');
        throw new NotFound();

        // @codeCoverageIgnoreEnd
    }

    /**
     * Retrieves an array of states for a located actor
     *
     * @param ReflectionClass $reflection The class we're loading states for
     * @param ActorReference $reference
     * @return array
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ReflectionException
     */
    protected function getStates(ReflectionClass $reflection, ActorReference $reference, DaprClient $client): array
    {
        $constructor = $reflection->getMethod('__construct');
        $states = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType) {
                $typeName = $type->getName();
                if (class_exists($typeName)) {
                    $reflectedType = new ReflectionClass($typeName);
                    if ($reflectedType->isSubclassOf(ActorState::class)) {
                        $state = $this->container->make($typeName);
                        $this->beginTransaction(
                            $state,
                            $reflectedType,
                            $reference,
                            $client,
                            $this->getCacheForActor($reference, $typeName),
                        );

                        $states[$parameter->name] = $state;
                        $this->client->logger?->debug('Found state {t}', ['t' => $typeName]);
                    }
                }
            }
        }

        return $states;
    }

    /**
     * Begins an actor transaction
     *
     * @param ActorState $state The state to begin the transaction on
     * @param ReflectionClass $reflected_type The reflected class
     * @param string $dapr_type The dapr type
     * @param string $actor_id The actor id
     * @param ReflectionClass|null $original The child reflection
     *
     * @throws ReflectionException
     */
    protected function beginTransaction(
        ActorState $state,
        ReflectionClass $reflectedType,
        ActorReference $reference,
        DaprClient $client,
        CacheInterface $cache,
        null|ReflectionClass $original = null,
    ): void {
        if ($reflectedType->name !== ActorState::class) {
            $this->beginTransaction(
                $state,
                $reflectedType->getParentClass(),
                $reference,
                $client,
                $cache,
                $original ?? $reflectedType,
            );

            return;
        }
        $beginTransaction = $reflectedType->getMethod('beginTransaction');
        $beginTransaction->invoke($state, $reference, $client, $cache);
    }

    protected function getCacheForActor(ActorReference $reference, string $typeName): CacheInterface
    {
        return $this->factory->make($this->actorRuntimeConfiguration->cacheClass, [
            'reference' => $reference,
            'stateName' => $typeName,
        ]);
    }

    /**
     * Instantiates an actor implementation
     *
     * @param ReflectionClass $reflection
     * @param string $dapr_type
     * @param string $id
     * @param array $states
     *
     * @return IActor
     * @throws DependencyException
     * @throws NotFoundException
     */
    protected function getActor(ReflectionClass $reflection, ActorReference $reference, array $states): IActor
    {
        $states['id'] = $reference->getActorId();
        $this->container->set(ActorReference::class, $reference);
        $actor = $this->factory->make($reflection->getName(), $states);
        $activationTracker = hash('sha256', $reference->getActorType() . $reference->getActorId());
        $activationTracker =
            rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'dapr_' . $activationTracker;

        $isActivated = file_exists($activationTracker);

        if (!$isActivated) {
            $this->client->logger?->info('Activating {type}||{id}', [
                'type' => $reference->getActorType(),
                'id' => $reference->getActorId(),
            ]);
            touch($activationTracker);
            $actor->onActivation();
        }

        return $actor;
    }

    /**
     * @param ActorState[] $states
     *
     * @throws DaprException
     * @throws DependencyException
     * @throws NotFoundException
     */
    protected function commit(array $states): void
    {
        foreach ($states as $state) {
            $state->saveState();
        }
    }
}
