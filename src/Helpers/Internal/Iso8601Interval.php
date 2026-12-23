<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

use DateInterval;

/**
 * Date intervals as ISO-8601 durations, such as `PT1H30M`.
 *
 * @internal
 */
final class Iso8601Interval
{
    private function __construct() {}

    /**
     * @throws \JsonException When the interval is a relative date-string interval or has mixed-sign components
     */
    public static function format(DateInterval $value): string
    {
        $vars = get_object_vars($value);
        if ($vars['from_string'] === true) {
            throw new \JsonException(
                "Cannot encode relative DateInterval created from date string '{$vars['date_string']}' as an ISO 8601 duration.",
            );
        }

        $components = [$value->y, $value->m, $value->d, $value->h, $value->i, $value->s, $value->f];
        $hasPositive = array_any($components, static fn(int|float $n): bool => $n > 0);
        $hasNegative = array_any($components, static fn(int|float $n): bool => $n < 0);
        if ($hasPositive && $hasNegative) {
            throw new \JsonException('Cannot encode DateInterval with mixed-sign components as an ISO 8601 duration.');
        }

        $negative = $hasNegative ? $value->invert === 0 : $value->invert === 1;
        $duration = sprintf(
            'P%dY%dM%dDT%dH%dM%dS',
            abs($value->y),
            abs($value->m),
            abs($value->d),
            abs($value->h),
            abs($value->i),
            abs($value->s),
        );
        $fraction = rtrim(rtrim(sprintf('%.6F', abs($value->f)), '0'), '.');
        if ($fraction !== '' && $fraction !== '0') {
            $duration = substr($duration, 0, -1) . substr($fraction, 1) . 'S';
        }

        return ($negative ? '-' : '') . $duration;
    }

    /**
     * Parses what {@see format()} returns, supporting an optional leading `-` and up to six
     * fractional digits on seconds (neither accepted by `DateInterval::__construct()`).
     *
     * @throws \Exception When the string is not a valid duration
     */
    public static function parse(string $duration): DateInterval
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
}
