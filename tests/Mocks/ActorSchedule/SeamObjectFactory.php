<?php

declare(strict_types=1);

namespace Dapr\Mocks\ActorSchedule;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\ConstructorObjectFactory;
use Dapr\Actors\ObjectFactory;
use Dapr\Client\Handlers\ActorHandler;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * {@see ObjectFactory} seam double with controlled suspension points and generation-tracked actor/cache construction.
 */
final class SeamObjectFactory implements ObjectFactory
{
    private readonly ConstructorObjectFactory $fallback;

    /** @var array<string, array{key: string, type: string, generation: int}> fiber => pending activation metadata */
    private array $pendingActivationByFiber = [];

    /** @var ?Closure(string, array<string, mixed>, ActorWorld, Seams): ?object */
    private ?Closure $customMaker = null;

    public function __construct(
        private readonly ActorWorld $world,
        private readonly Seams $seams,
        private readonly ActorHandler $actorHandler,
        private readonly LoggerInterface $logger,
    ) {
        $this->fallback = new ConstructorObjectFactory();
    }

    /**
     * Optional override to customize instance creation (e.g. testing instance reuse or cloning).
     *
     * @param ?Closure(string, array<string, mixed>, ActorWorld, Seams): ?object $maker
     */
    public function withCustomMaker(?Closure $maker): self
    {
        $this->customMaker = $maker;

        return $this;
    }

    #[\Override]
    public function make(string $className, array $parameters = []): object
    {
        $kind = match (true) {
            $className === SeamCache::class => 'cache',
            is_subclass_of($className, ActorState::class) => 'state',
            $className === SeamActor::class => 'actor',
            default => 'other',
        };

        $this->seams->point(Seams::FACTORY_MAKE, [
            'kind' => $kind,
            'class' => $className,
            'stateName' => $parameters['stateName'] ?? null,
        ]);

        if ($this->customMaker !== null) {
            $custom = ($this->customMaker)($className, $parameters, $this->world, $this->seams);
            if ($custom !== null) {
                return $custom;
            }
        }

        if ($className === SeamCache::class) {
            $reference = $parameters['reference'] ?? null;
            $stateName = $parameters['stateName'] ?? '';
            if (!$reference instanceof ActorReference || !is_string($stateName)) {
                throw new InvalidArgumentException('SeamCache requires ActorReference and string stateName');
            }

            $key = ActorWorld::keyOf($reference);
            $generation = 0;
            if ($stateName !== '') {
                $generation = $this->world->beginActivationConstruction($key);
                $this->pendingActivationByFiber[ScheduleSession::currentFiberName()] = [
                    'key' => $key,
                    'type' => $reference->getActorType(),
                    'generation' => $generation,
                ];
            }

            return new SeamCache($reference, $stateName, $this->world, $this->seams, $generation);
        }

        if ($className === SeamActorState::class) {
            return new SeamActorState($this->actorHandler, $this->logger);
        }

        if ($className === SeamActor::class) {
            $fiber = ScheduleSession::currentFiberName();
            $pending = $this->pendingActivationByFiber[$fiber] ?? null;
            unset($this->pendingActivationByFiber[$fiber]);

            $id = (string) ($parameters['id'] ?? '');
            $state = $parameters['state'] ?? null;
            if (!$state instanceof SeamActorState) {
                throw new InvalidArgumentException('SeamActor requires SeamActorState');
            }

            $type = $pending['type'] ?? 'SeamActor';
            $key = $pending['key'] ?? ActorWorld::keyFor($type, $id);
            $generation = $pending['generation'] ?? $this->world->beginActivationConstruction($key);

            return new SeamActor($id, $state, $this->world, $this->seams, $type, $generation, $key);
        }

        return $this->fallback->make($className, $parameters);
    }
}
