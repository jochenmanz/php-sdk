<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal;

use Dapr\Actors\ObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\Container;

/**
 * @internal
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
