<?php

declare(strict_types=1);

namespace Dapr\Helpers;

use DateInterval;
use DateTime;
use LogicException;

class FormatsHelper
{
    public const string FROM_INTERVAL = '%hh%im%ss%fus';
    private const int DAY_IN_HOURS = 24;
    private const float NANOSECOND_TO_SECOND = 1.0000E-9;
    private const float MICROSECOND_TO_SECOND = 0.000001;
    private const float MILLISECOND_TO_SECOND = 0.001;

    public static function normalizeInterval(null|DateInterval $interval): string
    {
        if ($interval === null) {
            return '';
        }

        $diff = self::coalesce($interval);

        if ($diff->m || $diff->y) {
            throw new LogicException('Interval cannot use months or years with Dapr');
        }

        return $diff->format(self::FROM_INTERVAL);
    }

    private static function coalesce(DateInterval $interval): DateInterval
    {
        $from = new DateTime();
        $to = clone $from;
        $to = $to->add($interval);
        $diff = $to->diff($from, true);
        $diff->h += $diff->d * self::DAY_IN_HOURS;
        $diff->d = 0;

        return $diff;
    }

    public static function fromDaprInterval(string $daprInterval): null|DateInterval
    {
        $daprInterval = str_replace('@every ', '', $daprInterval);

        if ($daprInterval === '') {
            return null;
        }

        $parts = array_combine(
            preg_split('/[0-9]/', $daprInterval, 0, PREG_SPLIT_NO_EMPTY),
            preg_split('/[a-z]/', $daprInterval, 0, PREG_SPLIT_NO_EMPTY),
        );
        $interval = ['PT'];
        $seconds = 0.0;
        foreach ($parts as $time => $value) {
            $seconds += match ($time) {
                'ns' => (float) $value * self::NANOSECOND_TO_SECOND,
                'us', 'µs' => (float) $value * self::MICROSECOND_TO_SECOND,
                'ms' => (float) $value * self::MILLISECOND_TO_SECOND,
                's' => (float) $value,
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
