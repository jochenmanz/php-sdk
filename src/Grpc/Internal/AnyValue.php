<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

/**
 * Converts the payload of a `google.protobuf.Any` to the PHP value that Dapr's HTTP API would return as JSON.
 *
 * @internal
 */
final class AnyValue
{
    /** Integers up to here survive the double that `google.protobuf.Value` stores numbers in. */
    private const float LARGEST_INTEGER = 9_007_199_254_740_991.0;

    private function __construct() {}

    /**
     * @param array{type_url: string, value: string}|null $any
     *
     * @throws MalformedMessage when the payload is not of the declared type
     */
    public static function decode(?array $any): mixed
    {
        if ($any === null) {
            return null;
        }
        $type = substr($any['type_url'], (int) strrpos($any['type_url'], '/') + 1);

        return match ($type) {
            'google.protobuf.Value' => self::fromValue(new Codec()->decode('Value', $any['value'])),
            'google.protobuf.StringValue' => new Codec()->decode('StringValue', $any['value'])['value'],
            // SDKs that schedule over gRPC may send bytes without declaring a type.
            default => json_validate($any['value']) ? json_decode($any['value'], true) : $any['value'],
        };
    }

    /**
     * @param array<string, mixed> $value a decoded `google.protobuf.Value`, which holds one of these fields
     */
    private static function fromValue(array $value): mixed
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
                self::fromValue(...),
                $value['struct_value']['fields'],
            ),
            array_key_exists('list_value', $value) => array_map(self::fromValue(...), $value['list_value']['values']),
            array_key_exists('number_value', $value) => self::number($value['number_value']),
            default => $value['string_value'] ?? $value['bool_value'] ?? null,
        };
    }

    private static function number(float $number): int|float
    {
        return floor($number) === $number && abs($number) <= self::LARGEST_INTEGER ? (int) $number : $number;
    }
}
