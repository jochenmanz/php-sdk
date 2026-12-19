<?php

declare(strict_types=1);

namespace Dapr\Helpers;

/**
 * Dapr's HTTP API takes request metadata as `metadata.<name>` query parameters.
 *
 * @internal used by the SDK's own handlers; not part of the public API
 */
final class MetadataQuery
{
    /**
     * @param array<int|string, mixed> $metadata
     * @return array<string, mixed>
     */
    public static function from(array $metadata): array
    {
        return array_combine(
            array_map(static fn(int|string $name): string => "metadata.{$name}", array_keys($metadata)),
            // A bool is `true`/`false` in the query, as in a body, not PHP's `1` and ``
            array_map(static fn(mixed $value): mixed => is_bool($value)
                ? MetadataValue::toString($value)
                : $value, $metadata),
        );
    }
}
