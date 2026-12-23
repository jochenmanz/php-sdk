<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

/**
 * @internal
 */
final class GoDuration
{
    /** @var array<string, float> */
    private const array SECONDS_PER_UNIT = [
        'ns' => 1.0E-9,
        'us' => 0.000_001,
        // Micro sign (U+00B5) and Greek letter mu (U+03BC)
        'µs' => 0.000_001,
        'μs' => 0.000_001,
        'ms' => 0.001,
        's' => 1.0,
    ];

    private function __construct() {}

    /**
     * Converts a Go duration string to an ISO-8601 duration with hours, minutes, and (fractional) seconds.
     * Hours and minutes retain their units (e.g., `72h` stays 72 hours); fractional hours or minutes carry into smaller units.
     *
     * @throws \InvalidArgumentException When the string is not a valid Go duration
     */
    public static function toIso8601(string $duration): string
    {
        // Go accepts a leading `+`, bare `0`, and fractions without leading or trailing digits.
        $unsigned = str_starts_with($duration, '+') ? substr($duration, 1) : $duration;
        $unsigned = $unsigned === '0' ? '0s' : $unsigned;
        $parts = [];
        preg_match_all('/(\d+\.?\d*|\.\d+)(ns|us|µs|μs|ms|h|m|s)/u', $unsigned, $parts, PREG_SET_ORDER);
        if ($parts === [] || implode('', array_column($parts, 0)) !== $unsigned) {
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
        // Convert to whole microseconds first so rounding carries into seconds instead of truncating.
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
     * Formats a day-and-time interval as a Go duration (`<hours>h<minutes>m<seconds>s<microseconds>us`).
     * Derived from the interval's own fields rather than adding to the current date, avoiding calendar dependencies
     * such as month boundaries (45 days) or DST transitions.
     *
     * @throws \LogicException When the interval specifies months or years, which have no fixed duration
     * @throws \InvalidArgumentException When the interval is negative (unsupported by Dapr Go durations)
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
