<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Internal;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The times for which Dapr can set a timer: those that a protobuf Timestamp can hold.
 *
 * @internal
 */
final class TimerRange
{
    /** Unix seconds for 9999-12-31T23:59:59Z */
    private const int LAST_SECOND = 253_402_300_799;

    private const int FIRST_SECOND = -62_135_596_800;

    private function __construct() {}

    /**
     * @throws InvalidArgumentException when `$seconds` is longer than the whole range
     */
    public static function after(DateTimeImmutable $now, int|float $seconds): DateTimeImmutable
    {
        if (!is_finite((float) $seconds) || abs($seconds) > (self::LAST_SECOND - self::FIRST_SECOND)) {
            throw new InvalidArgumentException('Invalid timer delay');
        }
        // Large microsecond counts overflow the relative date parser.
        $whole = (int) $seconds;
        $fraction = (int) round(($seconds - $whole) * 1_000_000);
        return $now->modify(sprintf('%+d seconds %+d microseconds', $whole, $fraction));
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertContains(DateTimeImmutable $fireAt): void
    {
        if ($fireAt->getTimestamp() < self::FIRST_SECOND || $fireAt->getTimestamp() > self::LAST_SECOND) {
            throw new InvalidArgumentException('Deadline outside the supported timer range');
        }
    }

    /**
     * $time plus $milliseconds, or null when the result lies after the last protobuf Timestamp. The
     * comparison is on whole seconds, so no addition can overflow even for a delay of PHP_INT_MAX.
     */
    public static function afterMilliseconds(DateTimeImmutable $time, int $milliseconds): ?DateTimeImmutable
    {
        $seconds = (int) $time->format('U');
        $microseconds = (int) $time->format('u') + (($milliseconds % 1000) * 1000);
        $added = intdiv($milliseconds, 1000) + intdiv($microseconds, 1_000_000);
        if ($added > (self::LAST_SECOND - $seconds)) {
            return null;
        }

        return $time->setTimestamp($seconds + $added)->modify('+' . ($microseconds % 1_000_000) . ' microseconds');
    }
}
