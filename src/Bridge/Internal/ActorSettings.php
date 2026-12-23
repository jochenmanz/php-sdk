<?php

declare(strict_types=1);

namespace Dapr\Bridge\Internal;

use DateInterval;
use Exception;

/**
 * Rules for the actor settings that the Symfony bundle and the Laravel provider have in common.
 *
 * @internal
 */
final class ActorSettings
{
    private function __construct() {}

    /**
     * The actor type of a class that is configured without one: its short name.
     */
    public static function defaultType(string $class): string
    {
        return basename(str_replace('\\', '/', $class));
    }

    /**
     * Reads a duration: positive integer seconds (also as the digit string an environment variable holds) or an
     * ISO 8601 duration. Months and years have no fixed length, and Dapr cannot take them.
     *
     * @return DateInterval|null `null` when the value is neither
     */
    public static function duration(mixed $value): ?DateInterval
    {
        // @mago-expect analysis:mixed-assignment — an untyped setting; it is narrowed below
        $seconds = is_string($value) && ctype_digit($value) ? (int) $value : $value;
        if (is_int($seconds)) {
            return $seconds > 0 ? new DateInterval("PT{$seconds}S") : null;
        }
        if (!is_string($seconds)) {
            return null;
        }
        try {
            $interval = new DateInterval($seconds);
        } catch (Exception) {
            return null;
        }

        return $interval->y || $interval->m ? null : $interval;
    }
}
