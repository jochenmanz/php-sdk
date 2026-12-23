<?php

declare(strict_types=1);

namespace Dapr\Bridge\Internal;

use InvalidArgumentException;

/**
 * Reads single values of the framework settings; an invalid one fails with an exception that names the key.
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
        return match (true) {
            // An environment variable that is set but empty arrives as an empty string
            ($entry[$key] ?? '') === '' => null,
            is_string($entry[$key]) => $entry[$key],
            // YAML reads a name such as `123` as an integer
            is_int($entry[$key]) => (string) $entry[$key],
            default => throw new InvalidArgumentException("{$path}.{$key} must be a string"),
        };
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    public static function optionalInt(array $entry, string $key, string $path): ?int
    {
        return ($entry[$key] ?? null) === null || is_int($entry[$key])
            ? $entry[$key] ?? null
            : throw new InvalidArgumentException("{$path}.{$key} must be an integer");
    }

    /**
     * @return list<array<array-key, mixed>> the entries of a list-shaped block such as `dapr.bindings`
     */
    public static function entries(string $key, mixed $entries): array
    {
        if (!self::isListOf($entries, static fn(mixed $entry): bool => is_array($entry))) {
            throw new InvalidArgumentException("dapr.{$key} must be a list of arrays");
        }

        /** @var list<array<array-key, mixed>> $entries */
        return $entries;
    }

    /**
     * @return list<array<array-key, mixed>|string> the entries of a block that also takes class names
     */
    public static function entriesOrNames(string $key, mixed $entries): array
    {
        if (!self::isListOf($entries, static fn(mixed $entry): bool => is_array($entry) || is_string($entry))) {
            throw new InvalidArgumentException("dapr.{$key} must be a list of arrays or handler class names");
        }

        /** @var list<array<array-key, mixed>|string> $entries */
        return $entries;
    }

    /**
     * @param \Closure(mixed): bool $isEntry
     */
    private static function isListOf(mixed $entries, \Closure $isEntry): bool
    {
        return is_array($entries) && array_is_list($entries) && array_all($entries, $isEntry);
    }
}
