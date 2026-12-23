<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\Internal\JsonHelper;
use Psr\Http\Message\ResponseInterface;

/**
 * JSON validation boundary for sidecar responses: converts undecodable or malformed bodies into
 * {@see MalformedResponse} (with HTTP status and raw body) instead of bare `JsonException` or `TypeError`.
 *
 * @internal
 */
final class ResponseJson
{
    private function __construct() {}

    /**
     * @throws MalformedResponse when the body is not valid JSON
     */
    public static function value(ResponseInterface $response, string $expected): mixed
    {
        return self::parse($response, $response->getBody()->getContents(), $expected);
    }

    /**
     * @throws MalformedResponse when the body is not valid JSON
     */
    public static function parse(ResponseInterface $response, string $body, string $expected): mixed
    {
        try {
            return JsonHelper::decode($body);
        } catch (\JsonException) {
            throw MalformedResponse::expected($expected, $response, $body);
        }
    }

    /**
     * @param ?\Closure(array<array-key, mixed>): bool $valid
     *
     * @return array<array-key, mixed>
     *
     * @throws MalformedResponse
     */
    public static function decode(ResponseInterface $response, string $expected, ?\Closure $valid = null): array
    {
        $body = $response->getBody()->getContents();
        try {
            // @mago-expect analysis:mixed-assignment — JSON is narrowed right below
            $value = JsonHelper::decode($body);
        } catch (\JsonException) {
            throw MalformedResponse::expected($expected, $response, $body);
        }
        if (!is_array($value) || $valid !== null && !$valid($value)) {
            throw MalformedResponse::expected($expected, $response, $body);
        }

        return $value;
    }

    /**
     * Checks that each named field is absent, null, or matches one of its allowed types.
     * Dapr omits zero values, so missing fields are treated as valid.
     *
     * @param array<array-key, mixed> $record
     * @param array<string, list<string>> $types allowed `get_debug_type()` names per field
     */
    public static function optional(array $record, array $types): bool
    {
        return array_all($types, static fn(array $allowed, string $field): bool => in_array(
            get_debug_type($record[$field] ?? null),
            ['null', ...$allowed],
            true,
        ));
    }

    /**
     * @param array<array-key, mixed> $value
     * @param list<string> $strings the fields that must be strings
     * @param array<string, list<string>> $optional see {@see optional()}
     */
    public static function listOfRecords(array $value, string $key, array $strings, array $optional = []): bool
    {
        // @mago-expect analysis:mixed-assignment — checked right below
        $list = $value[$key] ?? [];

        return is_array($list) && array_is_list($list) && self::records($list, $strings, $optional);
    }

    /**
     * @param array<array-key, mixed> $list
     * @param list<string> $strings the fields that must be strings
     * @param array<string, list<string>> $optional see {@see optional()}
     */
    public static function records(array $list, array $strings, array $optional = []): bool
    {
        return array_all(
            $list,
            static fn(mixed $record): bool => (
                is_array($record)
                && array_all($strings, static fn(string $field): bool => is_string($record[$field] ?? null))
                && self::optional($record, $optional)
            ),
        );
    }
}
