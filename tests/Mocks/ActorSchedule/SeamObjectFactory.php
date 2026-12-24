<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Closure;
use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Actors\ObjectFactory;

final class SeamObjectFactory implements ObjectFactory
{
    private readonly ConstructorObjectFactory $fallback;

    /** @var ?Closure(string, array<string, mixed>, ActorWorld, Seams): ?object */
    private ?Closure $customMaker = null;

    public function __construct(
        private readonly ActorWorld $world,
        private readonly Seams $seams,
    ) {
        $this->fallback = new ConstructorObjectFactory();
    }

    /**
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
            $className === SeamActor::class => 'actor',
            default => 'other',
        };

        $this->seams->point(Seams::FACTORY_MAKE, [
            'kind' => $kind,
            'class' => $className,
        ]);

        if ($this->customMaker !== null) {
            $custom = ($this->customMaker)($className, $parameters, $this->world, $this->seams);
            if ($custom !== null) {
                return $custom;
            }
        }

        if ($className === SeamActor::class) {
            $id = (string) ($parameters['id'] ?? '');
            $key = ActorWorld::keyFor('SeamActor', $id);

            return new SeamActor($id, $this->world, $this->seams, 'SeamActor', $this->world->beginActivationConstruction($key));
        }

        return $this->fallback->make($className, $parameters);
    }
}
