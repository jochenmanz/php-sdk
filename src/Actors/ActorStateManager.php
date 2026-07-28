<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\exceptions\DaprException;
use Dapr\exceptions\SaveStateFailure;
use DI\DependencyException;
use DI\FactoryInterface;
use DI\NotFoundException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionNamedType;

class ActorStateManager
{
    public function __construct(
        private ActorConfig $actorConfig,
        private FactoryInterface $factory,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return ActorState[]
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function resolveStates(ReflectionClass $reflection, ActorReference $reference): array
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
                        $state = $this->factory->make($typeName);
                        $state->init($reference, $this->getCacheForActor($reference, $reflectedType->name));
                        $states[$parameter->name] = $state;
                        $this->logger->debug('Found state {t}', ['t' => $typeName]);
                    }
                }
            }
        }

        return $states;
    }

    public function getCacheForActor(ActorReference $reference, string $stateName): CacheInterface
    {
        return $this->factory->make($this->actorConfig->getCacheClass(), [
            'reference' => $reference,
            'stateName' => $stateName,
        ]);
    }

    /**
     * @param ActorState[] $states
     *
     * @throws SaveStateFailure
     */
    public function commit(array $states): void
    {
        foreach ($states as $state) {
            try {
                $state->saveState();
            } catch (DaprException|DependencyException|NotFoundException $e) {
                throw new SaveStateFailure('Failed to commit actor state', previous: $e);
            }
        }
    }
}
