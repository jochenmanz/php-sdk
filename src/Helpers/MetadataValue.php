<?php

declare(strict_types=1);

namespace Dapr\Helpers;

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
