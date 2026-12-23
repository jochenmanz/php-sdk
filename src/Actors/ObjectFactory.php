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
     * @param array<string, mixed> $parameters constructor arguments keyed by parameter name; unknown names are
     *                                         ignored, and supplied values take precedence over registered services
     *
     * @return T
     *
     * @throws ObjectCreationFailed when a required dependency cannot be resolved
     */
    public function make(string $class, array $parameters = []): object;
}
