<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use InvalidArgumentException;

/**
 * Guards integers that travel in a 32-bit protobuf field, where a larger one would silently become another number.
 *
 * @internal
 */
final class Uint32
{
    private const int MAX = 0xFFFF_FFFF;

    private function __construct() {}

    /**
     * @throws InvalidArgumentException when `$value` does not fit
     */
    public static function require(int $value, string $name, int $min = 0): int
    {
        return $value >= $min && $value <= self::MAX
            ? $value
            : throw new InvalidArgumentException("{$name} must be between {$min} and " . self::MAX . ", got {$value}");
    }
}
