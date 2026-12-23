<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use ReflectionClass;

/**
 * Reads dates from decoded JSON.
 *
 * @internal
 */
final class DateValue
{
    private function __construct() {}

    /**
     * @param class-string<DateTimeInterface> $className
     */
    public static function parse(string $className, string $value): DateTimeInterface
    {
        if (!class_exists($className)) {
            return new DateTimeImmutable($value);
        }

        $reflection = new ReflectionClass($className);
        if (!$reflection->isInstantiable()) {
            throw new InvalidArgumentException(sprintf('Class %s cannot be hydrated.', $className));
        }

        return $reflection->newInstance($value);
    }

    /**
     * The date in the array that PHP's own `json_encode()` makes of a date object, together with its timezone.
     *
     * @param array{date: mixed, timezone?: mixed, ...} $data
     */
    public static function fromExport(array $data): mixed
    {
        return is_string($data['date']) && is_string($data['timezone'] ?? null)
            ? new DateTimeImmutable($data['date'], new DateTimeZone($data['timezone']))->format('x-m-d H:i:s.u e')
            : $data['date'];
    }
}
