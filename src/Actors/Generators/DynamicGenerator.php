<?php

declare(strict_types=1);

namespace Dapr\Actors\Generators;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Attributes\Delete;
use Dapr\Actors\Attributes\Get;
use Dapr\Actors\Attributes\Post;
use Dapr\Actors\Attributes\Put;
use Dapr\Actors\Internal\InternalProxy;
use Dapr\Client\Handlers\ActorHandler;
use JetBrains\PhpStorm\Pure;
use LogicException;
use Nette\PhpGenerator\InterfaceType;
use Nette\PhpGenerator\Method;

/**
 * Class DynamicGenerator
 *
 * Uses some quirks of PHP magic functions to provide a proxy
 *
 * @package Dapr\Actors\Generators
 */
class DynamicGenerator extends GenerateProxy
{
    #[Pure]
    public function __construct(string $interface, string $daprType, ActorHandler $actorHandler)
    {
        parent::__construct($interface, $daprType, $actorHandler);
    }

    #[\Override]
    public function getProxy(string $id): InternalProxy
    {
        $currentProxy = new InternalProxy();
        $interface = InterfaceType::from($this->interface);
        $methods = $this->getMethods($interface);
        $currentProxy->DAPR_TYPE = $this->daprType;

        $reflection = new \ReflectionClass($currentProxy);
        $property = $reflection->getProperty('actorHandler');
        $property->setValue($currentProxy, $this->actorHandler);
        $reference = $reflection->getProperty('reference');
        $actorReference = new ActorReference($id, $this->daprType);
        $reference->setValue($currentProxy, $actorReference);

        foreach ($methods as $method) {
            $currentProxy->{$method->getName()} = $this->generateMethod($method, $id);
        }

        $currentProxy->getActorReference = fn(): \Dapr\Actors\ActorReference => $actorReference;

        return $currentProxy;
    }

    #[\Override]
    protected function generateFailureMethod(Method $method): callable
    {
        return function () use ($method): never {
            throw new LogicException("Cannot call {$method->getName()} from outside the actor.");
        };
    }

    #[\Override]
    protected function generateProxyMethod(Method $method, string $id): callable
    {
        $httpMethod = count($method->getParameters()) === 0 ? 'GET' : 'POST';
        foreach ($method->getAttributes() as $attribute) {
            $httpMethod = match ($attribute->getName()) {
                Get::class => 'GET',
                Post::class => 'POST',
                Put::class => 'PUT',
                Delete::class => 'DELETE',
                default => $httpMethod,
            };
        }
        $reference = new ActorReference($id, $this->daprType);
        $actorMethod = $method->getName();
        $returnType = $method->getReturnType();

        return function (mixed ...$params) use ($id, $httpMethod, $reference, $actorMethod, $returnType): mixed {
            /**
             * @var ActorHandler $actorHandler
             */
            $result = $this->actorHandler->invokeActorMethod(
                $httpMethod,
                $reference,
                $actorMethod,
                $params[0] ?? null,
                $returnType ?? 'array',
            );

            if ($returnType) {
                return $result;
            }

            return null;
        };
    }

    #[\Override]
    protected function generateGetId(Method $method, string $id): callable
    {
        return fn(): string => $id;
    }
}
