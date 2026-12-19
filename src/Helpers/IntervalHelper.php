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
            return self::fromIso8601($daprInterval);
        }

        return self::fromIso8601(Internal\GoDuration::toIso8601($daprInterval));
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

    /** The repetition count of an ISO-8601 repeating interval (`R3/PT5S` is 3), or null when it has none. */
    public static function repetitionsOf(string $daprInterval): ?int
    {
        $match = [];

        return preg_match('#^R(\d+)/#', trim($daprInterval), $match) === 1 ? (int) $match[1] : null;
    }
}
