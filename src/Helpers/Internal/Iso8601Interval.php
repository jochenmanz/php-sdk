<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

use DateInterval;

/**
 * Formats fixed `DateInterval` values into ISO-8601 duration strings with an optional leading `-` and up to six
 * fractional digits, matching {@see \Dapr\Helpers\IntervalHelper::fromIso8601()}.
 *
 * @internal
 */
final class Iso8601Interval
{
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
}
