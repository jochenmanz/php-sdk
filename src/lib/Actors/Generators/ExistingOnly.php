<?php

declare(strict_types=1);


namespace Dapr\Actors\Generators;

use Dapr\Actors\IActor;
use Dapr\Client\DaprClient;
use DI\DependencyException;
use DI\NotFoundException;
use JetBrains\PhpStorm\Pure;
use LogicException;
use Nette\PhpGenerator\Method;

/**
 * Class ExistingOnly
 *
 * Only allows existing proxies to be used. Does not generate a proxy.
 *
 * @package Dapr\Actors\Generators
 */
class ExistingOnly extends GenerateProxy
{
    #[Pure]
    public function __construct(string $interface, string $daprType, DaprClient $client)
    {
        parent::__construct($interface, $daprType, $client);
    }

    /**
     * @param string $id
     *
     * @return IActor|mixed
     * @throws DependencyException
     * @throws NotFoundException
     */
    #[\Override]
    public function getProxy(string $id)
    {
        $reflection = new \ReflectionClass($this->getFullClassName());
        $proxy = $reflection->newInstance($this->client);
        $proxy->id = $id;

        return $proxy;
    }

    /**
     * @codeCoverageIgnore Never happens
     * @param Method $method
     */
    #[\Override]
    protected function generateFailureMethod(Method $method): void
    {
        throw new LogicException();
    }

    /**
     * @codeCoverageIgnore Never happens
     * @param Method $method
     * @param string $id
     */
    #[\Override]
    protected function generateProxyMethod(Method $method, string $id): void
    {
        throw new LogicException();
    }

    /**
     * @codeCoverageIgnore Never happens
     * @param Method $method
     * @param string $id
     */
    #[\Override]
    protected function generateGetId(Method $method, string $id): void
    {
        throw new LogicException();
    }
}
