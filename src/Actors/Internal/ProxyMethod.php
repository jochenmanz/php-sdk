<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use ReflectionMethod;
use ReflectionNamedType;

/**
 * The source of one method of a generated actor proxy: the interface's signature, with untyped parameters (a legal
 * widening, so the remote actor validates them) and the declared return type, forwarding to the remote actor.
 *
 * @internal
 */
final class ProxyMethod
{
    /**
     * Methods of {@see \Dapr\Actors\Actor} that the runtime calls on the actor itself; a proxy has no business with them.
     */
    private const array RUNTIME_ONLY = ['remind', 'onactivation', 'ondeactivation'];

    public static function source(ReflectionMethod $method): string
    {
        $name = $method->getName();
        $parameters = [];
        foreach ($method->getParameters() as $parameter) {
            $parameters[] =
                ($parameter->isPassedByReference() ? '&' : '')
                . ($parameter->isVariadic() ? '...' : '')
                . '$'
                . $parameter->getName()
                . ($parameter->isOptional() && !$parameter->isVariadic() ? ' = null' : '');
        }

        $returnType = $method->getReturnType();
        $signature = sprintf(
            '    public %sfunction %s%s(%s)%s',
            $method->isStatic() ? 'static ' : '',
            $method->returnsReference() ? '&' : '',
            $name,
            implode(', ', $parameters),
            $returnType === null ? '' : ': ' . TypeDeclaration::render($returnType, $method->getDeclaringClass()),
        );

        $export = var_export($name, true);
        $body = match (true) {
            $method->isStatic()
                => "throw new \\BadMethodCallException('Static method ' . {$export} . ' cannot be called on a remote actor');",
            in_array(strtolower($name), self::RUNTIME_ONLY, true)
                => "throw new \\BadMethodCallException({$export} . '() is called by the actor runtime, not through a proxy');",
            strtolower($name) === 'gettype' => 'return $this->getActorReference()->getActorType();',
            strtolower($name) === 'getid' => 'return $this->getActorReference()->getActorId();',
            $returnType instanceof ReflectionNamedType && in_array($returnType->getName(), ['void', 'never'], true)
                => "\$this->invokeRemote({$export}, \\func_get_args());"
                . ($returnType->getName() === 'never' ? " throw new \\LogicException({$export} . '() returned');" : ''),
            default => "return \$this->invokeRemote({$export}, \\func_get_args());",
        };

        return "{$signature}\n    {\n        {$body}\n    }\n";
    }
}
