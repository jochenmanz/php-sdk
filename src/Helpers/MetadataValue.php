<?php

declare(strict_types=1);

namespace Dapr\Helpers;

/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
final class MetadataValue
{
    /**
     * Metadata for a request body, which the sidecar reads as a string map: a bool, int or float value becomes its
     * text (`true`, `60`), other values pass as they are, and an empty map is `{}`, never `[]`.
     *
     * @param array<array-key, mixed> $metadata
     */
    public static function map(array $metadata): object
    {
        return (object) array_map(static fn(mixed $value): mixed => is_bool($value)
            || is_int($value)
            || is_float($value)
                ? self::toString(is_float($value) ? (string) $value : $value)
                : $value, $metadata);
    }

    public static function toString(bool|int|string $value): string
    {
        return match ($value) {
            true => 'true',
            false => 'false',
            default => (string) $value,
        };
    }
}
