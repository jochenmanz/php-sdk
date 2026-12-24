<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Internal\ConstructorCall;
use Dapr\Actors\ObjectFactory;

/**
 * Dependencies are not autowired recursively; register the services actors and states need.
 *
 * @internal
 */
final readonly class ConstructorObjectFactory implements ObjectFactory
{
    /**
     * @param array<string, object> $services
     */
    public function __construct(
        private array $services = [],
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        return new ConstructorCall(fn(string $type): ?object => $this->services[$type] ?? null)->make(
            $class,
            $parameters,
        );
    }
}
