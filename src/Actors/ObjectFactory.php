<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\exceptions\ObjectCreationFailed;

/**
 * Builds the objects the actor runtime owns: actors, their state objects and cache objects.
 *
 * The core ships {@see ConstructorObjectFactory}, which needs no container. Hosts that already have a
 * container plug in an adapter instead, so actors can declare their own service dependencies.
 */
interface ObjectFactory
{
    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param array<string, mixed> $parameters constructor arguments by parameter name; names the constructor
     *                                         does not declare are ignored, all others win over services
     *
     * @return T
     *
     * @throws ObjectCreationFailed when the object cannot be built because a dependency cannot be resolved
     */
    public function make(string $class, array $parameters = []): object;
}
