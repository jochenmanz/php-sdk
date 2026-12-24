<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use AllowDynamicProperties;
use Dapr\Actors\ActorTrait;
use Dapr\Helpers\Internal\Hydrator;

/**
 * @internal
 */
#[AllowDynamicProperties]
class InternalProxy
{
    // An actor's interface may have methods of its own with these names, which the proxy has to call remotely.
    use ActorTrait {
        getTimer as private;
        listTimers as private;
        listReminders as private;
    }

    /**
     * @param class-string $interface
     */
    final public function __construct(
        private readonly string $interface,
    ) {}

    public function __call(string $name, array $arguments): mixed
    {
        return $this->invokeRemote($name, $arguments);
    }

    /**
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

        // @mago-expect analysis:mixed-assignment — the actor handler returns the remote method's unconstrained value
        $result = $this->actorHandler->invoke($this->getActorReference(), $name, $arguments[0] ?? null);

        $returnType = $method->getReturnType();
        if ($returnType instanceof \ReflectionNamedType) {
            $typeName = $returnType->getName();
            if ($typeName === 'void') {
                return null;
            }
            // Classes, backed enums, and dates arrive in JSON form (array/object, scalar, or string).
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
