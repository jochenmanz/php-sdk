<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

use DateInterval;

/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
final class IntervalHelper
{
    public static function normalizeInterval(?DateInterval $interval): string
    {
        if ($interval === null) {
            return '';
        }

        return GoDuration::fromInterval($interval);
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
                return Iso8601Interval::parse($daprInterval);
            } catch (\DateMalformedIntervalStringException $malformed) {
                throw new \InvalidArgumentException("'{$daprInterval}' is not a Dapr interval", previous: $malformed);
            }
        }

        return Iso8601Interval::parse(GoDuration::toIso8601($daprInterval));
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
            GoDuration::toIso8601(substr($dueTime, 1)); // only checks the format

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
            ? "R{$repetitions}/" . Iso8601Interval::format($period)
            : self::normalizeInterval($period);
    }

    public static function repetitionsOf(string $daprInterval): ?int
    {
        $match = [];

        return preg_match('#^R(\d+)/#', trim($daprInterval), $match) === 1 ? (int) $match[1] : null;
    }
}
