<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\exceptions\DaprException;
use Dapr\exceptions\ObjectCreationFailed;
use Dapr\exceptions\SaveStateFailure;
use Psr\Log\LoggerInterface;

class ActorStateManager
{
    public function __construct(
        private ActorConfig $actorConfig,
        private ObjectFactory $factory,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return array<string, ActorState> states by constructor parameter name
     *
     * @throws ObjectCreationFailed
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

    /**
     * @throws ObjectCreationFailed
     */
    public function getCacheForActor(ActorReference $reference, string $stateName): CacheInterface
    {
        $cache = $this->factory->make($this->actorConfig->getCacheClass(), [
            'reference' => $reference,
            'stateName' => $stateName,
        ]);

        return $cache instanceof CacheInterface
            ? $cache
            : throw new ObjectCreationFailed(get_debug_type($cache) . ' is not a ' . CacheInterface::class);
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
            } catch (DaprException $e) {
                throw new SaveStateFailure('Failed to commit actor state', previous: $e);
            }
        }
    }
}
