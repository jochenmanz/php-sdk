<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

/**
 * What a read of an object's keys found: the hydrated values and the ETags, by property name.
 *
 * @internal
 */
final readonly class LoadedObject
{
    /**
     * @param array<string, mixed> $values
     * @param array<string, int|string|null> $etags
     */
    public function __construct(
        public array $values,
        public array $etags,
        public string $prefix,
    ) {}

    /**
     * Throws the `\TypeError` that assigning the values would raise. Once a state object routes its properties
     * through `__set`, nothing checks a property's declared type any more, so a load tries the values, strictly, on a
     * bare instance first.
     *
     * @param \ReflectionClass<object> $class
     */
    public function assertAssignableTo(\ReflectionClass $class): void
    {
        $probe = $class->newInstanceWithoutConstructor();
        // @mago-expect analysis:mixed-assignment — each value is the property's own type, which the assignment checks
        foreach ($this->values as $name => $value) {
            // A plain assignment in this strict_types file: unlike ReflectionProperty::setValue() it does not coerce
            // "42" into an int, which the hydration through __set() would then store unconverted.
            // @mago-expect analysis:string-member-selector — the property is a reflected declared one
            // @mago-expect analysis:ambiguous-object-property-access — the state class is only known at runtime
            $probe->$name = $value;
        }
    }
}
