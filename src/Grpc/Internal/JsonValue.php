<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

/**
 * Converts `google.protobuf.Value`, the protobuf form of a JSON value, to PHP.
 *
 * @internal
 */
final class JsonValue
{
    /** Integers up to here survive the double that `google.protobuf.Value` stores numbers in. */
    private const float LARGEST_INTEGER = 9_007_199_254_740_991.0;

    private function __construct() {}

    /**
     * @param array<string, mixed> $value a decoded `google.protobuf.Value`, which holds one of these fields
     */
    public static function fromMessage(array $value): mixed
    {
        /** @var array{
         *     number_value?: float,
         *     string_value?: string,
         *     bool_value?: bool,
         *     struct_value?: array{fields: array<string, array<string, mixed>>},
         *     list_value?: array{values: list<array<string, mixed>>},
         * } $value
         */
        return match (true) {
            array_key_exists('struct_value', $value) => array_map(
                self::fromMessage(...),
                $value['struct_value']['fields'],
            ),
            array_key_exists('list_value', $value) => array_map(self::fromMessage(...), $value['list_value']['values']),
            array_key_exists('number_value', $value) => self::number($value['number_value']),
            default => $value['string_value'] ?? $value['bool_value'] ?? null,
        };
    }

    public static function number(float $number): int|float
    {
        return floor($number) === $number && abs($number) <= self::LARGEST_INTEGER ? (int) $number : $number;
    }
}
