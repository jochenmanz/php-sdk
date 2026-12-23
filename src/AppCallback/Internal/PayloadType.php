<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\Exceptions\Http\MalformedPayload;
use Dapr\Helpers\Internal\Hydrator;
use InvalidArgumentException;
use ReflectionClass;

/**
 * Builds the object behind the `dataAs()` of the callback events.
 *
 * @internal
 */
final class PayloadType
{
    private function __construct() {}

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     *
     * @throws InvalidArgumentException when the type names no class that can be built: a mistake in the app, not in the payload
     * @throws MalformedPayload when the payload does not fit the class
     */
    public static function hydrate(string $type, mixed $data): object
    {
        if (!class_exists($type) && !interface_exists($type)) {
            throw new InvalidArgumentException("{$type} is not a class");
        }
        if (!self::canBeBuilt(new ReflectionClass($type))) {
            throw new InvalidArgumentException("{$type} cannot be built from a payload; name a concrete class");
        }

        // @mago-expect analysis:avoid-catching-error — a constructor or property of another type raises a TypeError
        // @mago-expect analysis:avoid-catching-error — and an unusable timezone name a ValueError
        try {
            // @mago-expect analysis:mixed-assignment — checked right below
            $object = Hydrator::hydrate($type, $data);
        } catch (InvalidArgumentException|\TypeError|\ValueError|\DateException $mismatch) {
            throw new MalformedPayload("The payload is no {$type}: {$mismatch->getMessage()}", previous: $mismatch);
        }

        if (!$object instanceof $type) {
            throw new MalformedPayload("The payload is no {$type}: it is " . get_debug_type($object));
        }

        // @mago-expect analysis:invalid-return-statement — mago does not narrow by a class-string<T>; checked right above
        return $object;
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private static function canBeBuilt(ReflectionClass $class): bool
    {
        return $class->isInstantiable()
        || $class->isEnum()
        || $class->getName() === \DateTimeInterface::class
        || $class->hasMethod('fromArray');
    }
}
