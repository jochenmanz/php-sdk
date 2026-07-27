<?php

declare(strict_types=1);

namespace Dapr\Actors\Generators;

use Dapr\Client\Handlers\ActorHandler;
use DI\DependencyException;
use DI\NotFoundException;
use InvalidArgumentException;

/**
 * Class ProxyFactory
 *
 * Factory for creating an actor proxy.
 *
 * @package Dapr\Actors\Generators
 */
class ProxyFactory
{
    public const int GENERATED = 0;
    public const int GENERATED_CACHED = 1;
    public const int DYNAMIC = 2;
    public const int ONLY_EXISTING = 4;

    /**
     * ProxyFactory constructor.
     *
     * @param int $mode
     */
    public function __construct(
        private readonly int $mode,
        private readonly ActorHandler $actorHandler,
    ) {}

    /**
     * @param $interface
     * @param $dapr_type
     *
     * @return IGenerateProxy
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function getGenerator(string $interface, string $daprType): IGenerateProxy
    {
        $params = ['interface' => $interface, 'dapr_type' => $daprType];

        return match ($this->mode) {
            ProxyFactory::DYNAMIC => new DynamicGenerator($interface, $daprType, $this->actorHandler),
            ProxyFactory::GENERATED_CACHED => new CachedGenerator($interface, $daprType, $this->actorHandler),
            ProxyFactory::GENERATED => new FileGenerator($interface, $daprType, $this->actorHandler),
            ProxyFactory::ONLY_EXISTING => new ExistingOnly($interface, $daprType, $this->actorHandler),
            default => throw new InvalidArgumentException('mode must be a supported mode'),
        };
    }
}
