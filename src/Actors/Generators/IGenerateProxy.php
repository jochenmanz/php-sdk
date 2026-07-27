<?php

declare(strict_types=1);

namespace Dapr\Actors\Generators;

use Dapr\Client\Handlers\ActorHandler;

/**
 * Interface IGenerateProxy
 *
 * All generators implement this interface.
 *
 * @package Dapr\Actors\Generators
 */
interface IGenerateProxy
{
    public function __construct(string $interface, string $daprType, ActorHandler $actorHandler);

    /**
     * Get a proxied type
     *
     * @param string $id The id of the type
     *
     * @return IActor An actor
     */
    public function getProxy(string $id);
}
