<?php

declare(strict_types=1);

namespace Dapr\Helpers;

use DateInterval;

/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per format that Dapr accepts
class IntervalHelper
{
    public static function normalizeInterval(?DateInterval $interval): string
    {
        if ($interval === null) {
            return '';
        }

        return Internal\GoDuration::fromInterval($interval);
    }

    /**
     * Parses an ISO-8601 duration formatted by `JsonHelper`, supporting an optional leading `-` and up to six
     * fractional digits on seconds (neither accepted by `DateInterval::__construct()`).
     *
     * @throws \Exception When the string is not a valid duration
     */
    public static function fromIso8601(string $duration): DateInterval
    {
        $negative = str_starts_with($duration, '-');
        $duration = $negative ? substr($duration, 1) : $duration;
        $fraction = 0.0;
        $match = [];
        if (preg_match('/(\d+)\.(\d{1,6})S$/D', $duration, $match) === 1) {
            $fraction = (int) $match[2] / (10 ** strlen($match[2]));
            $duration = substr($duration, 0, -strlen($match[0])) . $match[1] . 'S';
        }

        // Analyzer stubs declare `f` and `invert` read-only; set sign and fraction via __unserialize().
        $interval = new DateInterval($duration);
        $values = get_object_vars($interval);
        $values['f'] = $fraction;
        $values['invert'] = $negative ? 1 : 0;
        $interval->__unserialize($values);

        return $interval;
    }

    /**
     * Parses an interval returned by Dapr: a Go duration (`1h30m`, `500ms`, `0h0m1s0us`, optionally prefixed with
     * `@every `) or an ISO-8601 duration with an optional repetition count (`R3/PT5S`; use {@see repetitionsOf()} to
     * read the count). Hours and minutes retain their units (e.g., `72h` stays 72 hours).
     *
     * @throws \InvalidArgumentException When the string matches neither format
     */
    public static function fromDaprInterval(string $daprInterval): ?DateInterval
    {
        $daprInterval = trim(str_replace('@every ', '', $daprInterval));
        if ($daprInterval === '') {
            return null;
        }

        $repeated = [];
        if (preg_match('#^R\d*/(.+)$#D', $daprInterval, $repeated) === 1) {
            $daprInterval = $repeated[1];
        }
        if (str_starts_with($daprInterval, 'P') || str_starts_with($daprInterval, '-P')) {
            try {
                return self::fromIso8601($daprInterval);
            } catch (\DateMalformedIntervalStringException $malformed) {
                throw new \InvalidArgumentException("'{$daprInterval}' is not a Dapr interval", previous: $malformed);
            }
        }

        return self::fromIso8601(Internal\GoDuration::toIso8601($daprInterval));
    }

    /**
     * Returns the remaining time until a reminder's `dueTime`. Dapr echoes `dueTime` as registered—either an interval
     * or an RFC 3339 timestamp set by another SDK. Past, negative or empty values resolve to zero (`PT0S`).
     *
     * @throws \InvalidArgumentException When the string matches neither format
     */
    public static function untilDue(string $dueTime): DateInterval
    {
        // Go durations may be negative, which Dapr accepts as due at once.
        if (preg_match('/^-[\d.]/', $dueTime) === 1) {
            Internal\GoDuration::toIso8601(substr($dueTime, 1)); // only checks the format

            return new DateInterval('PT0S');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T/', $dueTime) !== 1) {
            return self::fromDaprInterval($dueTime) ?? new DateInterval('PT0S');
        }
        try {
            $seconds = new \DateTimeImmutable($dueTime)->getTimestamp() - time();
        } catch (\DateMalformedStringException $malformed) {
            throw new \InvalidArgumentException("'{$dueTime}' is not a Dapr due time", previous: $malformed);
        }

        return new DateInterval('PT' . max(0, $seconds) . 'S');
    }

    /**
     * Formats a reminder period for Dapr: a Go duration, or an ISO-8601 repeating interval (`R3/PT5S`) when a
     * repetition count is specified.
     */
    public static function reminderPeriod(?DateInterval $period, int $repetitions): string
    {
        return $repetitions >= 0 && $period !== null
            ? "R{$repetitions}/" . JsonHelper::formatInterval($period)
            : self::normalizeInterval($period);
    }

    public static function repetitionsOf(string $daprInterval): ?int
    {
        $match = [];

        return preg_match('#^R(\d+)/#', trim($daprInterval), $match) === 1 ? (int) $match[1] : null;
    }
}
