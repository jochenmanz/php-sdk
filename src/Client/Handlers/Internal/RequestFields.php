<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

/**
 * Optional fields of a JSON request body, spread into its array literal so an unset field is left out:
 * `[...RequestFields::optional('ttl', $ttl)]`.
 *
 * @internal
 */
final class RequestFields
{
    /** @return array<string, mixed> `[$key => $value]`, or nothing when the value is null. */
    public static function optional(string $key, mixed $value): array
    {
        return $value === null ? [] : [$key => $value];
    }

    /**
     * @param array<array-key, mixed>|null $value
     * @return array<string, object> `[$key => (object) $value]`, or nothing when the value is null.
     */
    public static function object(string $key, ?array $value): array
    {
        return $value === null ? [] : [$key => (object) $value];
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<string, array<array-key, mixed>> `[$key => $value]`, or nothing when the array is empty.
     */
    public static function nonEmpty(string $key, array $value): array
    {
        return $value === [] ? [] : [$key => $value];
    }
}
