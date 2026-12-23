<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\ActorReference;
use Dapr\Actors\ObjectFactory;
use Dapr\Client\Handlers\ActorHandler;

final readonly class HostedBindingFactory implements ObjectFactory
{
    public function __construct(
        private ObjectFactory $inner,
        private ActorHandler $handler,
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        $object = $this->inner->make($class, $parameters);
        if ($object instanceof HostedAliasActor) {
            $object->init($this->handler, new ActorReference('factory-id', 'FactoryType'));
        }

        return $object;
    }
}
