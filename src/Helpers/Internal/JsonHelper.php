<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
final class JsonHelper
{
    /** ISO 8601 with microseconds, the form of every date that the SDK sends. */
    public const string DATE_FORMAT = 'Y-m-d\TH:i:s.uP';

    public static function encode(mixed $value): string
    {
        return self::encodeNormalized(self::normalized($value));
    }

    /**
     * A copy of the value with what {@see encode()} writes for its dates, intervals and other objects.
     */
    public static function normalized(mixed $value): mixed
    {
        return is_array($value) || is_object($value) ? self::normalize($value, new \SplObjectStorage()) : $value;
    }

    public static function encodeNormalized(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function normalize(mixed $value, \SplObjectStorage $ancestors, int $depth = 0): mixed
    {
        if ($depth > 128) {
            throw new \JsonException('Maximum normalization depth exceeded', JSON_ERROR_DEPTH);
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(self::DATE_FORMAT);
        }
        if ($value instanceof \DateInterval) {
            return Iso8601Interval::format($value);
        }
        if (is_array($value)) {
            $result = [];
            // @mago-expect analysis:mixed-assignment — JSON values are intentionally heterogeneous and are normalized recursively.
            foreach ($value as $key => $entry) {
                $result[$key] = is_array($entry) || is_object($entry)
                    ? self::normalize($entry, $ancestors, $depth + 1)
                    : $entry;
            }
            return $result;
        }
        if ($value instanceof \UnitEnum && !$value instanceof \JsonSerializable) {
            return $value;
        }
        if (is_object($value)) {
            return self::normalizeObject($value, $ancestors, $depth);
        }

        return $value;
    }

    private static function normalizeObject(object $value, \SplObjectStorage $ancestors, int $depth): mixed
    {
        if ($ancestors->offsetExists($value)) {
            throw new \JsonException('Recursion detected', JSON_ERROR_RECURSION);
        }
        $ancestors[$value] = true;
        try {
            if ($value instanceof \JsonSerializable) {
                return self::normalize($value->jsonSerialize(), $ancestors, $depth + 1);
            }
            return (object) self::normalize(get_object_vars($value), $ancestors, $depth + 1);
        } finally {
            unset($ancestors[$value]);
        }
    }
}
