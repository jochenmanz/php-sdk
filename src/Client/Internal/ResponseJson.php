<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\JsonHelper;
use Psr\Http\Message\ResponseInterface;

/**
 * The JSON boundary of a sidecar answer: a body that is not JSON of the expected shape is a {@see MalformedResponse}
 * carrying the status and the body, never a bare `JsonException` or `TypeError`.
 *
 * @internal
 */
final class ResponseJson
{
    private function __construct() {}

    /**
     * The decoded body, any JSON value.
     *
     * @throws MalformedResponse when the body is not JSON
     */
    public static function value(ResponseInterface $response, string $expected): mixed
    {
        return self::parse($response, $response->getBody()->getContents(), $expected);
    }

    /**
     * `$body`, already read from `$response`, decoded as any JSON value.
     *
     * @throws MalformedResponse when the body is not JSON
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
     * The decoded body, which must be a JSON object or list, and checked by `$valid` when given.
     *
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
     * Whether `$value[$key]`, when present, is a list of arrays each holding the string fields `$strings`.
     *
     * @param array<array-key, mixed> $value
     * @param list<string> $strings
     */
    public static function listOfRecords(array $value, string $key, array $strings): bool
    {
        // @mago-expect analysis:mixed-assignment — checked right below
        $list = $value[$key] ?? [];

        return is_array($list) && array_is_list($list) && self::records($list, $strings);
    }

    /**
     * Whether every entry of `$list` is an array holding the string fields `$strings`.
     *
     * @param array<array-key, mixed> $list
     * @param list<string> $strings
     */
    public static function records(array $list, array $strings): bool
    {
        return array_all(
            $list,
            static fn(mixed $record): bool => (
                is_array($record)
                && array_all($strings, static fn(string $field): bool => is_string($record[$field] ?? null))
            ),
        );
    }
}
