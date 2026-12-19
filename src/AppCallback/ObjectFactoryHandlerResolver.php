<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Actors\ObjectFactory;

/**
 * Default {@see HandlerResolver}: the identifier is a class name that the configured {@see ObjectFactory} builds.
 */
final readonly class ObjectFactoryHandlerResolver implements HandlerResolver
{
    public function __construct(
        private ObjectFactory $factory,
    ) {}

    #[\Override]
    public function resolve(string $id): object
    {
        // @mago-expect analysis:possibly-invalid-argument — the identifier is a class name; the factory rejects unknown classes
        return $this->factory->make($id);
    }
}
