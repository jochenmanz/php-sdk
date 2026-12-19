<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use AllowDynamicProperties;
use Dapr\Actors\ActorTrait;
use Dapr\Actors\Attributes\Delete;
use Dapr\Actors\Attributes\Get;
use Dapr\Actors\Attributes\Post;
use Dapr\Actors\Attributes\Put;
use Dapr\Helpers\Hydrator;

/**
 * Forwards calls on an actor interface to the remote actor through the sidecar. {@see ProxyClass} declares the
 * interface-implementing subclass that {@see \Dapr\Actors\ActorProxy::get()} returns.
 *
 * @internal
 */
#[AllowDynamicProperties]
class InternalProxy
{
    use ActorTrait;

    private const HTTP_METHODS = [
        Get::class => 'GET',
        Post::class => 'POST',
        Put::class => 'PUT',
        Delete::class => 'DELETE',
    ];

    /**
     * @param class-string $interface
     */
    final public function __construct(
        private readonly string $interface,
    ) {}

    /**
     * Forwards every call on the proxy to {@see invokeRemote()}, which validates the name against the interface.
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->invokeRemote($name, $arguments);
    }

    /**
     * Invokes the interface method on the remote actor via the Dapr sidecar.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function invokeRemote(string $name, array $arguments): mixed
    {
        $interface = new \ReflectionClass($this->interface);
        if (!$interface->hasMethod($name)) {
            throw new \BadMethodCallException("{$this->interface}::{$name}() does not exist");
        }
        $method = $interface->getMethod($name);
        if ($method->getNumberOfParameters() > 1 || $method->isVariadic()) {
            throw new \BadMethodCallException(
                "{$this->interface}::{$name}() declares multiple or variadic parameters, but Dapr actor calls support only one argument",
            );
        }

        $httpMethod = $method->getNumberOfParameters() === 0 ? 'GET' : 'POST';
        foreach ($method->getAttributes() as $attribute) {
            $httpMethod = self::HTTP_METHODS[$attribute->getName()] ?? $httpMethod;
        }

        // @mago-expect analysis:mixed-assignment — the actor handler returns the remote method's unconstrained value
        $result = $this->actorHandler->invokeActorMethod(
            $httpMethod,
            $this->getActorReference(),
            $name,
            $arguments[0] ?? null,
        );

        $returnType = $method->getReturnType();
        if ($returnType instanceof \ReflectionNamedType) {
            $typeName = $returnType->getName();
            if ($typeName === 'void') {
                return null;
            }
            // A class, a backed enum or a date comes back in its JSON form: an object, a scalar or a string
            if (
                !$returnType->isBuiltin()
                && $result !== null
                && (class_exists($typeName) || interface_exists($typeName))
            ) {
                return Hydrator::hydrate($typeName, $result);
            }
        }

        return $result;
    }
}
