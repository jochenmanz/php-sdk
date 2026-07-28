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
    public function resolveStates(string $className, ActorReference $reference): array
    {
        $stateTypes = $this->actorConfig->getStateTypes($className);
        $states = [];
        foreach ($stateTypes as $paramName => $typeName) {
            $state = $this->factory->make($typeName);
            $state->init($reference, $this->getCacheForActor($reference, $typeName));
            $states[$paramName] = $state;
            // @infection-ignore-all — logger-only
            $this->logger->debug('Found state {t}', ['t' => $typeName]);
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
