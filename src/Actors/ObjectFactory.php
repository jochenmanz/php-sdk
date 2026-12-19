<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Exceptions\ObjectCreationFailed;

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
