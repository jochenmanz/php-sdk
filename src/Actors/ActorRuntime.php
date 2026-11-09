<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\exceptions\DaprException;
use Dapr\exceptions\Http\NotFound;
use Dapr\exceptions\SaveStateFailure;
use Dapr\Helpers\Hydrator;
use DI\DependencyException;
use DI\FactoryInterface;
use DI\NotFoundException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionException;

class ActorRuntime
{
    /** @var array<string, true> */
    private array $activeActors = [];

    public function __construct(
        private ActorConfig $actorConfig,
        private ActorStateManager $stateManager,
        private FactoryInterface $factory,
        private LoggerInterface $logger,
    ) {}

    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        try {
            $class = $this->actorConfig->getActorClass($reference->getActorType());
            if ($class === null || !class_exists($class)) {
                throw new NotFound("No actor registered for type '{$reference->getActorType()}'");
            }

            $reflection = new ReflectionClass($class);
            if (!$reflection->implementsInterface(IActor::class) || !$reflection->isInstantiable()) {
                throw new NotFound("Actor class '{$class}' is not a valid actor implementation");
            }

            $states = $this->stateManager->resolveStates($class, $reference);
            $actor = $this->factory->make($reflection->getName(), [...$states, 'id' => $reference->getActorId()]);
            $activationKey = $this->activationKey($reference);
            if (!isset($this->activeActors[$activationKey])) {
                $actor->onActivation();
                $this->activeActors[$activationKey] = true;
            }
        } catch (NotFound $e) {
            throw $e;
        } catch (\Throwable $exception) {
            // @infection-ignore-all — logger-only
            $this->logger->critical('Failed to resolve actor: {message}', ['message' => $exception->getMessage()]);
            throw new NotFound('Actor could not be located', previous: $exception);
        }

        $result = $loan($actor);

        $this->stateManager->commit($states);

        return $result;
    }

    /**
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
        $cache->clearActor($reference->getActorType(), $actor->getId());
        $actor->onDeactivation();
        unset($this->activeActors[$this->activationKey(
            new ActorReference((string) $actor->getId(), $actorType ?? $reference->getActorType()),
        )]);
    }

    private function activationKey(ActorReference $reference): string
    {
        return $reference->getActorType() . ':' . $reference->getActorId();
    }
}
