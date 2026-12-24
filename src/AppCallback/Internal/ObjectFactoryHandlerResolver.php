<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\Internal\HandlerResolver;

/**
 * @internal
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
