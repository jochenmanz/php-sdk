<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Closure;
use Dapr\Exceptions\MalformedResponse;
use Psr\Http\Message\ResponseInterface;
use UnexpectedValueException;

/**
 * JSON boundary for the alpha search and vector APIs. Dapr omits fields that have their default value, so a missing one is
 * read as that. A field of the wrong type is an `UnexpectedValueException`, which {@see read()} reports.
 *
 * @internal
 */
final class AlphaResponse
{
    /**
     * @template T
     *
     * @param Closure(array<array-key, mixed>): T $read
     *
     * @return T
     *
     * @throws MalformedResponse when the answer is no JSON object, or one of its fields has the wrong type
     */
    public static function read(ResponseInterface $response, Closure $read): mixed
    {
        $body = $response->getBody()->getContents();
        // @mago-expect analysis:mixed-assignment — JSON is narrowed right below
        $value = ResponseJson::parse($response, $body, 'a JSON object');
        if (!is_array($value)) {
            throw MalformedResponse::expected('a JSON object', $response, $body);
        }
        try {
            return $read($value);
        } catch (UnexpectedValueException $wrong) {
            throw MalformedResponse::expected("valid: {$wrong->getMessage()}", $response, $body);
        }
    }

    /** @param array<array-key, mixed> $value */
    public static function string(array $value, string $key, string $default = ''): string
    {
        return self::optionalString($value, $key) ?? $default;
    }

    /** @param array<array-key, mixed> $value */
    public static function optionalString(array $value, string $key): ?string
    {
        // @mago-expect analysis:mixed-assignment — checked right below
        $field = $value[$key] ?? null;

        return $field === null || is_string($field) ? $field : throw self::wrong($key, 'a string');
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    public static function object(array $value, string $key): array
    {
        return self::optionalObject($value, $key) ?? [];
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return ?array<array-key, mixed>
     */
    public static function optionalObject(array $value, string $key): ?array
    {
        // @mago-expect analysis:mixed-assignment — checked right below
        $field = $value[$key] ?? null;

        return $field === null || is_array($field) ? $field : throw self::wrong($key, 'an object');
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return list<array<array-key, mixed>>
     */
    public static function objects(array $value, string $key): array
    {
        return array_map(
            static fn(mixed $entry): array => is_array($entry) ? $entry : throw self::wrong($key, 'a list of objects'),
            self::items($value, $key),
        );
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return list<string>
     */
    public static function names(array $value, string $key): array
    {
        return array_map(
            static fn(mixed $entry): string => is_string($entry)
                ? $entry
                : throw self::wrong($key, 'a list of strings'),
            self::items($value, $key),
        );
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return list<float|int>
     */
    public static function numbers(array $value, string $key): array
    {
        return array_map(
            static fn(mixed $entry): float|int => is_int($entry) || is_float($entry)
                ? $entry
                : throw self::wrong($key, 'a list of numbers'),
            self::items($value, $key),
        );
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<string, string>
     */
    public static function strings(array $value, string $key): array
    {
        $result = [];
        // @mago-expect analysis:mixed-assignment — checked right below
        foreach (self::object($value, $key) as $name => $entry) {
            $result[(string) $name] = is_string($entry) ? $entry : throw self::wrong($key, 'an object of strings');
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return ?string a decimal string, because the 64-bit unsigned count may not fit a PHP integer
     */
    public static function count(array $value, string $key): ?string
    {
        // @mago-expect analysis:mixed-assignment — checked right below
        $field = $value[$key] ?? null;

        return match (true) {
            $field === null => null,
            is_int($field), is_string($field) && ctype_digit($field) => (string) $field,
            default => throw self::wrong($key, 'a count'),
        };
    }

    /** @param array<array-key, mixed> $value */
    public static function integer(array $value, string $key): int
    {
        // @mago-expect analysis:mixed-assignment — checked right below
        $field = $value[$key] ?? 0;

        return is_int($field) ? $field : throw self::wrong($key, 'an integer');
    }

    /** @param array<array-key, mixed> $value */
    public static function number(array $value, string $key): float
    {
        // @mago-expect analysis:mixed-assignment — checked right below
        $field = $value[$key] ?? 0.0;

        return match (true) {
            is_int($field), is_float($field) => (float) $field,
            // JSON has no numbers for these, so Dapr writes them as text
            $field === 'NaN' => NAN,
            $field === 'Infinity' => INF,
            $field === '-Infinity' => -INF,
            default => throw self::wrong($key, 'a number'),
        };
    }

    /** @param array<array-key, mixed> $value */
    public static function bytes(array $value, string $key): ?string
    {
        $encoded = self::optionalString($value, $key);
        if ($encoded === null) {
            return null;
        }
        $bytes = base64_decode($encoded, true);

        return $bytes === false ? throw self::wrong($key, 'encoded as base64') : $bytes;
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return list<mixed>
     */
    private static function items(array $value, string $key): array
    {
        // @mago-expect analysis:mixed-assignment — checked right below
        $field = $value[$key] ?? [];

        return is_array($field) && array_is_list($field) ? $field : throw self::wrong($key, 'a list');
    }

    private static function wrong(string $key, string $expected): UnexpectedValueException
    {
        return new UnexpectedValueException("'{$key}' must be {$expected}");
    }
}
