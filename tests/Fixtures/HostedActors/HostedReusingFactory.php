<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\Actor;
use Dapr\Actors\ObjectFactory;

final class HostedReusingFactory implements ObjectFactory
{
    /** @var array<string, object> */
    private array $instances = [];

    public function __construct(
        private readonly ObjectFactory $inner,
        private readonly bool $cloning = false,
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        if (!is_subclass_of($class, Actor::class)) {
            return $this->inner->make($class, $parameters);
        }

        if ($this->cloning && isset($this->instances[$class])) {
            return clone $this->instances[$class];
        }

        return $this->instances[$class] ??= $this->inner->make($class, $parameters);
    }
}
