<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
final class MetadataValue
{
    /**
     * Normalizes request-body metadata to a JSON object whose scalar values are stringified (`true`, `60`).
     * Returns an object so an empty map encodes as `{}` rather than `[]`.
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
