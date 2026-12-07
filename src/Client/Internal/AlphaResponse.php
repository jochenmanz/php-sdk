<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\JsonHelper;
use Psr\Http\Message\ResponseInterface;

/** @internal JSON boundary for the alpha search and vector APIs. */
final class AlphaResponse
{
    /** @return array<array-key, mixed> */
    public static function decode(ResponseInterface $response): array
    {
        $body = $response->getBody()->getContents();
        // @mago-expect analysis:mixed-assignment — JSON is narrowed at the boundary.
        $value = JsonHelper::decode($body);
        if (!is_array($value)) {
            throw MalformedResponse::expected('a JSON object', $response, $body);
        }
        return $value;
    }

    /** @param array<array-key, mixed> $value */
    public static function string(array $value, string $key, string $default = ''): string
    {
        return is_string($value[$key] ?? null) ? $value[$key] : $default;
    }

    /** @param array<array-key, mixed> $value
     * @return array<array-key, mixed> */
    public static function object(array $value, string $key): array
    {
        return is_array($value[$key] ?? null) ? $value[$key] : [];
    }

    /** @param array<array-key, mixed> $value
     * @return list<array<array-key, mixed>> */
    public static function objects(array $value, string $key): array
    {
        return array_values(array_filter(self::object($value, $key), is_array(...)));
    }

    /** @param array<array-key, mixed> $value
     * @return array<string, string> */
    public static function strings(array $value, string $key): array
    {
        $result = [];
        foreach (array_filter(self::object($value, $key), is_string(...)) as $name => $entry) {
            $result[(string) $name] = $entry;
        }
        return $result;
    }

    /** @param array<array-key, mixed> $value */
    public static function count(array $value, string $key): ?string
    {
        return is_string($value[$key] ?? null) || is_int($value[$key] ?? null) ? (string) $value[$key] : null;
    }

    /** @param array<array-key, mixed> $value */
    public static function number(array $value, string $key): float
    {
        return is_float($value[$key] ?? null) || is_int($value[$key] ?? null) ? (float) $value[$key] : 0.0;
    }

    public static function bytes(string $encoded): string
    {
        $bytes = base64_decode($encoded, true);
        if ($bytes === false) {
            throw new \UnexpectedValueException('An alpha API bytes field must be base64 encoded.');
        }
        return $bytes;
    }
}
