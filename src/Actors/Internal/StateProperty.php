<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Helpers\Internal\Hydrator;
use DateException;
use InvalidArgumentException;
use ReflectionProperty;
use TypeError;
use ValueError;

/**
 * Reads and writes a property of a state object as JSON.
 *
 * @internal
 */
final class StateProperty
{
    public readonly string $name;

    private ?PropertySnapshot $latest = null;

    public function __construct(
        private readonly object $state,
        private readonly ReflectionProperty $property,
    ) {
        $this->name = $property->name;
    }

    public function hasValue(): bool
    {
        return $this->property->isInitialized($this->state);
    }

    /**
     * @return ?PropertySnapshot null without a value
     *
     * @throws \JsonException when the value has no JSON
     */
    public function snapshot(): ?PropertySnapshot
    {
        if (!$this->hasValue()) {
            return null;
        }

        // @mago-expect analysis:mixed-assignment — properties have any type
        $value = $this->property->getValue($this->state);

        return $this->latest?->isKnownToBe($value) ? $this->latest : ($this->latest = PropertySnapshot::of($value));
    }

    /**
     * @param mixed $value decoded JSON
     *
     * @throws InvalidArgumentException when the value does not fit the property
     */
    public function assign(mixed $value): void
    {
        // @mago-expect analysis:avoid-catching-error — a constructor or property of another type raises a TypeError
        // @mago-expect analysis:avoid-catching-error — and an unusable timezone name a ValueError
        try {
            // @mago-expect analysis:mixed-assignment — properties have any type
            $typed = Hydrator::resolveFromProperty($this->property, $value);
            $this->latest = is_array($typed) ? PropertySnapshot::ofStored($typed) : null;
            $this->property->setValue($this->state, $typed);
        } catch (TypeError|ValueError|DateException|InvalidArgumentException $mismatch) {
            throw new InvalidArgumentException(
                "The stored value of '{$this->name}' does not fit {$this->property->class}: {$mismatch->getMessage()}",
                previous: $mismatch,
            );
        }
    }

    public function unset(): void
    {
        // In the scope of the class, because a property may be public to read and private to write.
        $name = $this->name;
        Closure::bind(
            function () use ($name): void {
                // @mago-expect analysis:string-member-selector — a declared property
                unset($this->{$name});
            },
            $this->state,
            $this->property->getDeclaringClass()->name,
        )();
    }
}
