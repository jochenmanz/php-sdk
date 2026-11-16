<?php

declare(strict_types=1);

namespace Dapr\Helpers;

use DateInterval;
use DateTimeImmutable;
use LogicException;

/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
class IntervalHelper
{
    public const string FROM_INTERVAL = '%hh%im%ss%fus';
    private const int DAY_IN_HOURS = 24;
    private const float NANOSECOND_TO_SECOND = 1.0000E-9;
    private const float MICROSECOND_TO_SECOND = 0.000_001;
    private const float MILLISECOND_TO_SECOND = 0.001;

    public static function normalizeInterval(?DateInterval $interval): string
    {
        if ($interval === null) {
            return '';
        }

        $from = new DateTimeImmutable();
        $to = $from->add($interval);
        $diff = $to->diff($from, true);

        if ($diff->m || $diff->y) {
            throw new LogicException('Interval cannot use months or years with Dapr');
        }

        $formatted = $diff->format(self::FROM_INTERVAL);
        $hours = (int) $diff->format('%h') + ((int) $diff->format('%d') * self::DAY_IN_HOURS);

        return str_replace($diff->format('%h') . 'h', $hours . 'h', $formatted);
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

    public static function fromDaprInterval(string $daprInterval): ?DateInterval
    {
        $daprInterval = str_replace('@every ', '', $daprInterval);

        if ($daprInterval === '') {
            return null;
        }

        $units = preg_split('/[0-9]/', $daprInterval, 0, PREG_SPLIT_NO_EMPTY);
        $values = preg_split('/[a-z]/', $daprInterval, 0, PREG_SPLIT_NO_EMPTY);
        if ($units === false || $values === false) {
            return null;
        }

        $parts = array_combine($units, $values);
        $interval = ['PT'];
        $seconds = 0.0;
        foreach ($parts as $time => $value) {
            $numericValue = is_numeric($value) ? (float) $value : 0.0;
            $seconds += match ($time) {
                'ns' => $numericValue * self::NANOSECOND_TO_SECOND,
                'us', 'µs' => $numericValue * self::MICROSECOND_TO_SECOND,
                'ms' => $numericValue * self::MILLISECOND_TO_SECOND,
                's' => $numericValue,
                default => 0,
            };
            $interval[] = match ($time) {
                'm' => $value . 'M',
                'h' => $value . 'H',
                default => null,
            };
        }
        if ($seconds > 0) {
            $interval[] = $seconds . 'S';
        }

        return new DateInterval(implode('', $interval));
    }
}
