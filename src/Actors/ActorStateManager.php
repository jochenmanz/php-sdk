<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Cache\CacheInterface;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\ObjectCreationFailed;
use Dapr\Exceptions\SaveStateFailure;
use Dapr\Exceptions\TaskCancelled;
use Psr\Log\LoggerInterface;

final class ActorStateManager
{
    public function __construct(
        private ActorConfig $actorConfig,
        private ObjectFactory $factory,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return array<string, ActorState> states by constructor parameter name
     */
    public function resolveStates(string $className, ActorReference $reference): array
    {
        $stateTypes = $this->actorConfig->getStateTypes($className);
        $states = [];
        foreach ($stateTypes as $paramName => $typeName) {
            $state = $this->factory->make($typeName);
            $state->init($reference, $this->getCacheForActor($reference, $typeName));
            $states[$paramName] = $state;
            $this->logger->debug('Found state {t}', ['t' => $typeName]);
        }

        return $states;
    }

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
     * Clears the cached states of the actor in memory and in storage.
     *
     * @internal
     */
    public function clearCache(ActorReference $reference): void
    {
        $this->getCacheForActor($reference, '')->clearActor($reference->getActorType(), $reference->getActorId());
    }

    /**
     * @param ActorState[] $states
     */
    public function commit(array $states): void
    {
        try {
            ActorState::saveBatch($states);
        } catch (DaprException $e) {
            throw new SaveStateFailure('Failed to commit actor state', previous: $e);
        }
    }

    /**
     * Rolls back every state object, catching failures so the ledger transition still runs cleanly.
     *
     * @internal
     *
     * @param ActorState[] $states
     *
     * @throws TaskCancelled after every state is rolled back
     */
    public function rollBack(array $states): bool
    {
        $ok = true;
        $cancelled = null;
        foreach ($states as $state) {
            try {
                $state->rollBack();
            } catch (TaskCancelled $cancellation) {
                $cancelled ??= $cancellation;
            } catch (\Throwable) {
                $ok = false;
            }
        }

        return $cancelled === null ? $ok : throw $cancelled;
    }
}
