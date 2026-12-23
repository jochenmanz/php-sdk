<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

use InvalidArgumentException;
use ReflectionFunction;
use TypeError;

/**
 * Converts decoded JSON to PHP's scalar types, by the rules that PHP applies to the constructor parameters of a class.
 *
 * @internal
 */
final class RawValue
{
    private function __construct() {}

    /**
     * `null` stays `null`.
     *
     * @param 'string'|'int'|'float'|'bool' $type
     *
     * @throws InvalidArgumentException when the value does not fit the type
     */
    public static function convert(string $type, mixed $data): string|int|float|bool|null
    {
        if ($data === null) {
            return null;
        }
        $convert = match ($type) {
            'string' => static fn(string $value): string => $value,
            'int' => static fn(int $value): int => $value,
            'float' => static fn(float $value): float => $value,
            'bool' => static fn(bool $value): bool => $value,
        };
        try {
            // A call through reflection converts its argument, although this file has strict types.
            // @mago-expect analysis:mixed-return-statement — the closures above return scalars
            return new ReflectionFunction($convert)->invoke($type === 'int' ? self::wholeNumber($data) : $data);
        } catch (TypeError) { // @mago-expect analysis:avoid-catching-error — raised for a value that does not fit
            throw new InvalidArgumentException(sprintf('Cannot hydrate %s from %s.', $type, get_debug_type($data)));
        }
    }

    /**
     * Returns the value unchanged unless it is a fraction, which PHP would truncate with only a deprecation notice.
     *
     * @throws InvalidArgumentException
     */
    public static function wholeNumber(mixed $data): mixed
    {
        return is_numeric($data) && fmod((float) $data, 1.0) !== 0.0
            ? throw new InvalidArgumentException("{$data} is not an integer.")
            : $data;
    }
}
