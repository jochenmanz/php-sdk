<?php

declare(strict_types=1);

namespace Dapr\Helpers;

use DateInterval;

/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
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
     * Reads an ISO-8601 duration as `JsonHelper` writes it: an optional leading `-` and up to six fractional digits
     * on the seconds, neither of which `DateInterval`'s own constructor accepts.
     *
     * @throws \Exception When the text is not a duration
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

        // The analyzer's stubs declare `f` and `invert` read-only, so the sign and fraction go in through
        // __unserialize(), which accepts the full property set.
        $interval = new DateInterval($duration);
        $values = get_object_vars($interval);
        $values['f'] = $fraction;
        $values['invert'] = $negative ? 1 : 0;
        $interval->__unserialize($values);

        return $interval;
    }

    /**
     * Reads an interval as Dapr reports it: a Go duration (`1h30m`, `500ms`, `0h0m1s0us`, optionally after `@every `)
     * or an ISO-8601 duration, which may carry a repetition (`R3/PT5S`; the repetition count is not part of the
     * interval, see {@see repetitionsOf()}). Hours and minutes keep their units, so `72h` stays 72 hours.
     *
     * @throws \InvalidArgumentException When the text is neither form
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
     * The time left until a reminder's `dueTime`, which Dapr reports exactly as it was registered: an interval, or the
     * RFC 3339 time that another SDK may have used. A time that has passed, or none, is due now.
     *
     * @throws \InvalidArgumentException When the text is neither
     */
    public static function untilDue(string $dueTime): DateInterval
    {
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
     * A reminder's period as Dapr reads it: a Go duration, or with a repetition count an ISO-8601 repeating interval
     * (`R3/PT5S`), the only form that carries one.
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
