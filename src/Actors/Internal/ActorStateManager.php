<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Cache\CacheInterface;
use Dapr\Actors\ObjectFactory;
use Dapr\Actors\TrackingState;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\ObjectCreationFailed;
use Dapr\Exceptions\SaveStateFailure;
use Dapr\Exceptions\TaskCancelled;
use Psr\Log\LoggerInterface;

/**
 * Creates the states of an actor with their caches, commits them and rolls them back.
 *
 * @internal
 */
final readonly class ActorStateManager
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
        if (method_exists($className, 'bindPlainStates')) {
            $stateTypes['plainStates'] = PlainStates::class;
        }
        foreach ($stateTypes as $paramName => $typeName) {
            $state = $this->factory->make($typeName);
            $state->init($reference, $this->getCacheForActor($reference, $typeName));
            $states[$paramName] = $state;
            $this->logger->debug('Found state {t}', ['t' => $typeName]);
        }

        return $states;
    }

    private function getCacheForActor(ActorReference $reference, string $stateName): CacheInterface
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
     */
    public function clearCache(ActorReference $reference): void
    {
        $this->getCacheForActor($reference, '')->clearActor($reference->getActorType(), $reference->getActorId());
    }

    /**
     * @param ActorState[] $states
     *
     * @return bool whether every cache was flushed, see {@see ActorState::saveBatch()}
     */
    public function commit(array $states): bool
    {
        try {
            $isClean = ActorState::saveBatch($states);
            $plain = $states['plainStates'] ?? null;
            if ($plain instanceof PlainStates) {
                $plain->reportLateWrites();
            }
            foreach ($states as $state) {
                $late = $state instanceof TrackingState ? $state->dropLateWrites() : [];
                if ($late !== []) {
                    $this->logger->error('{class} was changed while it was saved. Not saved: {properties}', [
                        'class' => $state::class,
                        'properties' => implode(', ', $late),
                    ]);
                }
            }

            return $isClean;
        } catch (DaprException $e) {
            throw new SaveStateFailure('Failed to commit actor state', previous: $e);
        }
    }

    /**
     * EXPERIMENT: after the rollback of a nested turn, the enclosing one goes on with the same objects.
     *
     * @param ActorState[] $states
     */
    public function rollBackNested(array $states): bool
    {
        $isOk = $this->rollBack($states);
        $plain = $states['plainStates'] ?? null;
        if (!$plain instanceof PlainStates) {
            return $isOk;
        }
        try {
            $plain->refresh();

            return $isOk;
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Rolls back every state object, catching failures so the ledger transition still runs cleanly.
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
