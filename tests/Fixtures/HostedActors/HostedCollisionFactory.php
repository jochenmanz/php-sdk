<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\Actor;
use Dapr\Actors\ObjectFactory;

final class HostedCollisionFactory implements ObjectFactory
{
    private ?object $original = null;
    private int $activations = 0;

    public function __construct(private readonly ObjectFactory $inner) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        if (!is_subclass_of($class, Actor::class)) {
            return $this->inner->make($class, $parameters);
        }
        $this->activations++;
        if ($this->activations === 1) {
            return $this->original = $this->inner->make($class, $parameters);
        }
        return $this->activations === 2 ? $this->inner->make($class, $parameters) : $this->original;
    }
}
