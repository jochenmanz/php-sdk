<?php

declare(strict_types=1);

namespace Dapr\Helpers;

class JsonHelper
{
    public static function encode(mixed $value): string
    {
        return json_encode(self::normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_RFC3339_EXTENDED);
        }
        if ($value instanceof \DateInterval) {
            $duration = $value->format('P%yY%mM%dDT%hH%iM%sS');
            $fraction = rtrim(rtrim(sprintf('%.6F', $value->f), '0'), '.');
            if ($fraction !== '' && $fraction !== '0') {
                $duration = substr($duration, 0, -1) . substr($fraction, 1) . 'S';
            }
            return $duration;
        }
        if (is_array($value)) {
            return array_map(self::normalize(...), $value);
        }
        if (is_object($value) && !$value instanceof \JsonSerializable) {
            return (object) self::normalize(get_object_vars($value));
        }
        if ($value instanceof \JsonSerializable) {
            return self::normalize($value->jsonSerialize());
        }

        return $value;
    }
}
