<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

/**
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
            // Serialize booleans as `true`/`false` to match request bodies, rather than PHP's `1`/``.
            array_map(static fn(mixed $value): mixed => is_bool($value)
                ? MetadataValue::toString($value)
                : $value, $metadata),
        );
    }
}
