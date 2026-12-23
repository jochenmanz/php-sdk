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
     * Converts each value to the type that its property declares, as PHP does without strict types: `"42"` fills an
     * `int`. The object itself cannot do that, because `__set()` skips the type of the property.
     *
     * @param \ReflectionClass<object> $class
     *
     * @throws \TypeError if a value does not fit its property
     */
    public function convertedTo(\ReflectionClass $class): self
    {
        $probe = $class->newInstanceWithoutConstructor();
        $values = [];
        // @mago-expect analysis:mixed-assignment — each value has the type of its property
        foreach ($this->values as $name => $value) {
            $property = $class->getProperty($name);
            $property->setValue($probe, $value);
            // @mago-expect analysis:mixed-assignment — each value has the type of its property
            $values[$name] = $property->getValue($probe);
        }

        return new self($values, $this->etags, $this->prefix);
    }
}
