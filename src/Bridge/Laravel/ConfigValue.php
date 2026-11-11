<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel;

use InvalidArgumentException;

/**
 * Typed reads of one entry of `config/dapr.php`. Each failure names the key, such as `dapr.bindings[0].handler`.
 *
 * @internal
 */
final class ConfigValue
{
    /**
     * @param array<array-key, mixed> $entry
     */
    public static function requiredString(array $entry, string $key, string $path): string
    {
        return (
            self::optionalString($entry, $key, $path) ?? throw new InvalidArgumentException(
                "{$path}.{$key} is required",
            )
        );
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    public static function optionalString(array $entry, string $key, string $path): ?string
    {
        $value = $entry[$key] ?? null;

        return match (true) {
            $value === null => null,
            is_string($value) && $value !== '' => $value,
            default => throw new InvalidArgumentException("{$path}.{$key} must be a non-empty string"),
        };
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    public static function optionalInt(array $entry, string $key, string $path): ?int
    {
        $value = $entry[$key] ?? null;

        return $value === null || is_int($value)
            ? $value
            : throw new InvalidArgumentException("{$path}.{$key} must be an integer");
    }

    /**
     * @return list<array<array-key, mixed>> the entries of a list-shaped block such as `dapr.bindings`
     */
    public static function entries(string $key, mixed $entries): array
    {
        if (
            !is_array($entries)
            || !array_is_list($entries)
            || !array_all($entries, static fn(mixed $entry): bool => is_array($entry))
        ) {
            throw new InvalidArgumentException("dapr.{$key} must be a list of arrays");
        }

        /** @var list<array<array-key, mixed>> $entries */
        return $entries;
    }
}
