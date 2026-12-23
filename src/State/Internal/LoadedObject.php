<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

/**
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
     * Verifies that each loaded value matches its property's declared type under strict typing. Once a state object
     * routes properties through `__set()`, PHP no longer enforces property types, so values are probed on a bare
     * instance first.
     *
     * @param \ReflectionClass<object> $class
     */
    public function assertAssignableTo(\ReflectionClass $class): void
    {
        $probe = $class->newInstanceWithoutConstructor();
        // @mago-expect analysis:mixed-assignment — each value is the property's own type, which the assignment checks
        foreach ($this->values as $name => $value) {
            // Direct assignment under strict_types: unlike ReflectionProperty::setValue(), this rejects coercion such
            // as "42" for an int rather than letting __set() store the unconverted string.
            // @mago-expect analysis:string-member-selector — targets a reflected declared property
            // @mago-expect analysis:ambiguous-object-property-access — the state class is known only at runtime
            $probe->$name = $value;
        }
    }
}
