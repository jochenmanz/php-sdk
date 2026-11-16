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

    /**
     * @param class-string $interface
     */
    final public function __construct(
        private readonly string $interface,
    ) {}

    /**
     * Rejects names the interface does not declare, with the same message a declared but unsupported method gets.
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
        if ($method->getNumberOfParameters() > 1) {
            throw new \BadMethodCallException(
                "{$this->interface}::{$name}() declares multiple parameters, but Dapr actor calls support only one argument",
            );
        }

        $httpMethod = $method->getNumberOfParameters() === 0 ? 'GET' : 'POST';
        foreach ($method->getAttributes() as $attribute) {
            $httpMethod = match ($attribute->getName()) {
                Get::class => 'GET',
                Post::class => 'POST',
                Put::class => 'PUT',
                Delete::class => 'DELETE',
                default => $httpMethod,
            };
        }

        // @mago-expect analysis:mixed-assignment — the actor handler returns the remote method's unconstrained value
        $result = $this->actorHandler->invokeActorMethod(
            $httpMethod,
            $this->getActorReference(),
            $name,
            $arguments[0] ?? null,
        );

        $returnType = $method->getReturnType();
        if (!$returnType instanceof \ReflectionNamedType) {
            return $result;
        }
        if ($returnType->getName() === 'void') {
            return null;
        }
        $className = $returnType->getName();
        if (!$returnType->isBuiltin() && is_array($result) && class_exists($className)) {
            return Hydrator::hydrateFromArray($className, $result);
        }

        return $result;
    }
}
