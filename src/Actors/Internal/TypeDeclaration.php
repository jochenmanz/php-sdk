<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * Renders a reflected type as source that means the same thing in another class: class names are fully qualified and
 * `self` names the class that declared it.
 *
 * @internal
 */
final class TypeDeclaration
{
    public static function render(ReflectionType $type, ReflectionClass $declaring): string
    {
        if ($type instanceof ReflectionUnionType) {
            return implode('|', array_map(static fn(ReflectionType $part): string => $part
                instanceof ReflectionIntersectionType
                    ? '(' . self::render($part, $declaring) . ')'
                    : self::render($part, $declaring), $type->getTypes()));
        }
        if ($type instanceof ReflectionIntersectionType) {
            return implode('&', array_map(static fn(ReflectionType $part): string => self::render(
                $part,
                $declaring,
            ), $type->getTypes()));
        }
        if (!$type instanceof ReflectionNamedType) {
            return (string) $type;
        }

        $name = $type->getName();
        $rendered = match (true) {
            $name === 'self' => '\\' . $declaring->getName(),
            $name === 'static', $type->isBuiltin() => $name,
            default => '\\' . $name,
        };

        return $type->allowsNull() && !in_array($name, ['mixed', 'null'], true) ? '?' . $rendered : $rendered;
    }
}
