<?php

declare(strict_types=1);

namespace Dapr\Bridge\PhpDi;

use Dapr\Actors\ObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use DI\FactoryInterface;
use Psr\Container\ContainerExceptionInterface;

/**
 * {@see ObjectFactory} backed by PHP-DI, which autowires actors, state objects and their service dependencies.
 */
final readonly class PhpDiObjectFactory implements ObjectFactory
{
    public function __construct(
        private FactoryInterface $factory,
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        try {
            // @mago-expect analysis:mixed-assignment — the container returns mixed; the class is checked below
            $object = $this->factory->make($class, $parameters);
        } catch (ContainerExceptionInterface $e) {
            throw new ObjectCreationFailed("Cannot create '{$class}': {$e->getMessage()}", previous: $e);
        }

        return $object instanceof $class
            ? $object
            : throw new ObjectCreationFailed(
                "Cannot create '{$class}': the container returned " . get_debug_type($object),
            );
    }
}
