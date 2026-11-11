<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel;

use Dapr\Actors\ObjectFactory;
use Dapr\exceptions\ObjectCreationFailed;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\Container;

/**
 * {@see ObjectFactory} backed by the Laravel container, which autowires actors, state objects and their
 * service dependencies. Runtime arguments are passed as named constructor overrides.
 */
final readonly class LaravelObjectFactory implements ObjectFactory
{
    public function __construct(
        private Container $container,
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        try {
            return $this->container->make($class, $parameters);
        } catch (BindingResolutionException $e) {
            throw new ObjectCreationFailed("Cannot create '{$class}': {$e->getMessage()}", previous: $e);
        }
    }
}
