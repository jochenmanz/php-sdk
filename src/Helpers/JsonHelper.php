<?php

declare(strict_types=1);

namespace Dapr\Helpers;

/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
class JsonHelper
{
    public static function encode(mixed $value): string
    {
        return json_encode(
            self::normalize($value, new \SplObjectStorage()),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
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
            return $value->format('Y-m-d\TH:i:s.uP');
        }
        if ($value instanceof \DateInterval) {
            return self::formatInterval($value);
        }
        if (is_array($value)) {
            $result = [];
            // @mago-expect analysis:mixed-assignment — JSON values are intentionally heterogeneous and are normalized recursively.
            foreach ($value as $key => $entry) {
                $result[$key] = self::normalize($entry, $ancestors, $depth + 1);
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

    private static function formatInterval(\DateInterval $value): string
    {
        $duration = $value->format('P%yY%mM%dDT%hH%iM%sS');
        $fraction = rtrim(rtrim(sprintf('%.6F', $value->f), '0'), '.');
        if ($fraction !== '' && $fraction !== '0') {
            $duration = substr($duration, 0, -1) . substr($fraction, 1) . 'S';
        }
        return ($value->invert === 1 ? '-' : '') . $duration;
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
