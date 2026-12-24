<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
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

    /**
     * @var array{array, string}|null an array as it came from the store, with its JSON. It contains no objects, so while it is
     *                                identical, it has not changed. PHP sees that at once.
     */
    private ?array $untouched = null;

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
     * @return ?string null without a value
     *
     * @throws \JsonException when the value has no JSON
     */
    public function json(): ?string
    {
        if (!$this->hasValue()) {
            return null;
        }

        // @mago-expect analysis:mixed-assignment — properties have any type
        $value = $this->property->getValue($this->state);

        return $this->untouched !== null && $value === $this->untouched[0]
            ? $this->untouched[1]
            : JsonHelper::encode($value);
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
            if (is_array($typed)) {
                $this->untouched = [$typed, json_encode($typed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
            }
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
