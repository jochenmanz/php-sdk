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
        if ($className === DateTimeInterface::class) {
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
     * @param array<array-key, mixed> $data
     *
     * @throws InvalidArgumentException when it is another array
     */
    public static function fromExport(array $data): string
    {
        if (!is_string($data['date'] ?? null)) {
            throw new InvalidArgumentException('Cannot hydrate a date from an array without a date.');
        }

        return is_string($data['timezone'] ?? null)
            ? new DateTimeImmutable($data['date'], new DateTimeZone($data['timezone']))->format('x-m-d H:i:s.u e')
            : $data['date'];
    }
}
