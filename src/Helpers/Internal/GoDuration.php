<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

/**
 * A Go duration (`1h30m`, `500ms`, `0h0m1s0us`) as Dapr writes intervals.
 *
 * @internal
 */
final class GoDuration
{
    /** @var array<string, float> Seconds per unit below a minute */
    private const array SECONDS_PER_UNIT = [
        'ns' => 1.0E-9,
        'us' => 0.000_001,
        'µs' => 0.000_001,
        'ms' => 0.001,
        's' => 1.0,
    ];

    private function __construct() {}

    /**
     * The same duration as an ISO-8601 duration with hours, minutes and (fractional) seconds. Hours and minutes keep
     * their units, so `72h` stays 72 hours; a fractional hour or minute carries into the smaller units.
     *
     * @throws \InvalidArgumentException When the text is not a Go duration
     */
    public static function toIso8601(string $duration): string
    {
        $parts = [];
        preg_match_all('/(\d+(?:\.\d+)?)(ns|us|µs|ms|h|m|s)/u', $duration, $parts, PREG_SET_ORDER);
        if ($parts === [] || implode('', array_column($parts, 0)) !== $duration) {
            throw new \InvalidArgumentException("'{$duration}' is not a Dapr interval");
        }

        $hours = 0.0;
        $minutes = 0.0;
        $seconds = 0.0;
        foreach ($parts as [, $value, $unit]) {
            $amount = is_numeric($value) ? (float) $value : 0.0;
            match ($unit) {
                'h' => $hours += $amount,
                'm' => $minutes += $amount,
                default => $seconds += $amount * self::SECONDS_PER_UNIT[$unit],
            };
        }
        $minutes += ($hours - floor($hours)) * 60;
        $seconds += ($minutes - floor($minutes)) * 60;
        // Whole microseconds first, so a fraction that rounds up carries into the seconds instead of vanishing
        $microseconds = (int) round($seconds * 1_000_000);
        $fraction = rtrim(sprintf('%06d', $microseconds % 1_000_000), '0');

        return sprintf(
            'PT%dH%dM%d%sS',
            (int) floor($hours),
            (int) floor($minutes),
            intdiv($microseconds, 1_000_000),
            $fraction === '' ? '' : '.' . $fraction,
        );
    }

    /**
     * A day-and-time interval as Dapr's Go duration, `<hours>h<minutes>m<seconds>s<microseconds>us`. Read from the
     * interval's own fields: adding it to today's date would make the result depend on the calendar (a 45-day interval
     * spans a month boundary, a day spans a clock change).
     *
     * @throws \LogicException for months or years, which have no fixed length
     * @throws \InvalidArgumentException for a negative interval: a Go duration takes a sign only in front, and Dapr has
     *                                   no use for one
     */
    public static function fromInterval(\DateInterval $interval): string
    {
        if ($interval->m !== 0 || $interval->y !== 0) {
            throw new \LogicException('Interval cannot use months or years with Dapr');
        }
        if (
            $interval->invert === 1
            || min($interval->d, $interval->h, $interval->i, $interval->s) < 0
            || $interval->f < 0
        ) {
            throw new \InvalidArgumentException('A Dapr interval cannot be negative');
        }

        $microseconds = (int) round($interval->f * 1_000_000);
        $seconds = ((((($interval->d * 24) + $interval->h) * 60) + $interval->i) * 60) + $interval->s;
        $seconds += intdiv($microseconds, 1_000_000);

        return sprintf(
            '%dh%dm%ds%dus',
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60),
            $seconds % 60,
            $microseconds % 1_000_000,
        );
    }
}
