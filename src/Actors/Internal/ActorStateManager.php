<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\ObjectFactory;
use Dapr\Exceptions\TaskCancelled;
use Psr\Log\LoggerInterface;

/**
 * Creates the states of an actor, commits them and rolls them back.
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
        foreach ($stateTypes as $paramName => $typeName) {
            $state = $this->factory->make($typeName);
            $state->init($reference);
            $states[$paramName] = $state;
            $this->logger->debug('Found state {t}', ['t' => $typeName]);
        }

        return $states;
    }

    /**
     * @param ActorState[] $states
     */
    public function commit(array $states): void
    {
        ActorState::saveBatch($states);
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
