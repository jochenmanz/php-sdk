<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Helpers\Internal\JsonHelper;

/**
 * The value of a state property at one moment, as JSON. It is encoded once at most, because a state can be large.
 *
 * @internal
 */
final class PropertySnapshot
{
    /**
     * @param ?array $array the value if it is an array without objects. Nothing can change it, so as long as the property is
     *                      identical to it, the property has not changed. PHP sees that without encoding it.
     * @param ?string $json null until it is needed
     */
    private function __construct(
        private readonly ?array $array,
        private ?string $json = null,
    ) {}

    /**
     * @param array $value decoded JSON
     */
    public static function ofStored(array $value): self
    {
        return new self($value);
    }

    /**
     * @throws \JsonException when the value has no JSON
     */
    public static function of(mixed $value): self
    {
        // Also a copy without references, through which the caller could still change the value.
        // @mago-expect analysis:mixed-assignment — properties have any type
        $copy = JsonHelper::normalized($value);

        return new self(is_array($copy) && $copy === $value ? $copy : null, JsonHelper::encodeNormalized($copy));
    }

    /** False if that cannot be said without encoding the value. */
    public function isKnownToBe(mixed $value): bool
    {
        return $this->array !== null && $this->array === $value;
    }

    public function json(): string
    {
        return $this->json ??= JsonHelper::encodeNormalized($this->array);
    }

    /** Whether both have the same JSON; null stands for a property without a value. */
    public static function areEqual(?self $one, ?self $other): bool
    {
        return $one === $other || $one !== null && $other !== null && $one->json() === $other->json();
    }
}
