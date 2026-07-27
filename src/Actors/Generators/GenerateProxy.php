<?php

declare(strict_types=1);

namespace Dapr\Actors\Generators;

use Dapr\Actors\IActor;
use Dapr\Client\Handlers\ActorHandler;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\InterfaceType;
use Nette\PhpGenerator\Method;

/**
 * Class GenerateProxy
 *
 * Base class that provides some basic functionality.
 *
 * @package Dapr\Actors\Generators
 */
abstract class GenerateProxy implements IGenerateProxy
{
    public function __construct(
        protected string $interface,
        protected string $daprType,
        protected ActorHandler $actorHandler,
    ) {}

    protected function generateMethod(Method $method, string $id): Method|callable|null
    {
        return match ($method->getName()) {
            'remind', 'onActivation', 'onDeactivation' => $this->generateFailureMethod($method),
            'createReminder', 'getReminder', 'deleteReminder', 'createTimer', 'deleteTimer' => null,
            'getId' => $this->generateGetId($method, $id),
            default => $this->generateProxyMethod($method, $id),
        };
    }

    /**
     * Generate a method that shouldn't be called from outside the actor.
     *
     * @param Method $method The method
     *
     * @return Method
     */
    abstract protected function generateFailureMethod(Method $method);

    /**
     * Write a method to get the current actor id.
     *
     * @param Method $method
     * @param string $id
     *
     * @return Method
     */
    abstract protected function generateGetId(Method $method, string $id);

    /**
     * Write a method that calls the actor.
     *
     * @param Method $method
     * @param string $id
     *
     * @return Method
     */
    abstract protected function generateProxyMethod(Method $method, string $id);

    /**
     * @param ClassType $interface
     *
     * @return Method[] available methods for the interface
     */
    protected function getMethods(ClassType|InterfaceType $interface): array
    {
        return [...$interface->getMethods(), ...InterfaceType::from(IActor::class)->getMethods()];
    }

    protected function getFullClassName(): string
    {
        return "\\" . $this->getNamespace() . "\\" . $this->getShortClassName();
    }

    protected function getNamespace(): string
    {
        return "Dapr\\Proxies";
    }

    protected function getShortClassName(): string
    {
        $internalType = preg_replace('/[^a-zA-Z0-9_]*/', '', $this->daprType);

        return 'dapr_proxy_' . $internalType;
    }
}
