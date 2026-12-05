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
     * through `__set`, nothing checks a property's declared type any more, so a load tries the values on a bare
     * instance first.
     *
     * @param \ReflectionClass<object> $class
     */
    public function assertAssignableTo(\ReflectionClass $class): void
    {
        $probe = $class->newInstanceWithoutConstructor();
        // @mago-expect analysis:mixed-assignment — each value is the property's own type, which the assignment checks
        foreach ($this->values as $name => $value) {
            $class->getProperty($name)->setValue($probe, $value);
        }
    }
}
