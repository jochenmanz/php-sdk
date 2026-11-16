<?php

declare(strict_types=1);

namespace Dapr\Helpers;

/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
final class MetadataValue
{
    public static function toString(bool|int|string $value): string
    {
        return match ($value) {
            true => 'true',
            false => 'false',
            default => (string) $value,
        };
    }
}
