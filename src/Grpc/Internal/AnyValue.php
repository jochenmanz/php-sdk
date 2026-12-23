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
    private function __construct() {}

    /** Well-known types whose JSON form is their `value` field. */
    private const array WRAPPERS = [
        'BoolValue' => true,
        'StringValue' => true,
        'Int32Value' => true,
        'UInt32Value' => true,
        'Int64Value' => true,
        'UInt64Value' => true,
        'FloatValue' => true,
        'DoubleValue' => true,
        'BytesValue' => true,
    ];

    private const string PACKAGE = 'google.protobuf.';

    /** Prefix of the type URL of a protobuf message. */
    private const string MESSAGE = 'type.googleapis.com/';

    /**
     * @param array{type_url: string, value: string}|null $any
     *
     * @return mixed for a message type that JSON cannot represent, an array with its `@type` and base64-encoded `value`
     *
     * @throws MalformedMessage when the payload is not of the declared type
     */
    public static function decode(?array $any): mixed
    {
        if ($any === null) {
            return null;
        }
        $type = substr($any['type_url'], (int) strrpos("/{$any['type_url']}", '/'));
        $name = self::isKnown($type) ? substr($type, strlen(self::PACKAGE)) : null;
        if ($name !== null) {
            return self::fromMessage($name, new Codec()->decode($name, $any['value']));
        }
        // SDKs that schedule over gRPC put plain JSON or text into the payload, without a type or with a label. The bytes
        // of a real message must not be read as JSON, although some happen to be valid.
        $isText = !str_starts_with($any['type_url'], self::MESSAGE) && mb_check_encoding($any['value'], 'UTF-8');

        return match (true) {
            $isText && json_validate($any['value']) => json_decode($any['value'], true),
            $type === '' => $any['value'],
            default => ['@type' => $any['type_url'], 'value' => base64_encode($any['value'])],
        };
    }

    /**
     * Removes the envelope that Dapr's HTTP API puts around the JSON form of a well-known type.
     */
    public static function unwrap(mixed $json): mixed
    {
        $type = is_array($json) && is_string($json['@type'] ?? null) ? $json['@type'] : '';

        return is_array($json)
        && array_keys(array_diff_key($json, ['@type' => 1])) === ['value']
        && self::isKnown(substr($type, (int) strrpos("/{$type}", '/')))
            ? $json['value']
            : $json;
    }

    private static function isKnown(string $type): bool
    {
        $name = str_starts_with($type, self::PACKAGE) ? substr($type, strlen(self::PACKAGE)) : '';

        return array_key_exists($name, self::WRAPPERS) || in_array($name, ['Value', 'Struct', 'ListValue'], true);
    }

    /**
     * @param array<string, mixed> $message
     */
    // @mago-expect analysis:invalid-type-cast — the codec decodes the field as a float
    private static function fromMessage(string $name, array $message): mixed
    {
        return match ($name) {
            'Value' => JsonValue::fromMessage($message),
            'Struct' => JsonValue::fromMessage(['struct_value' => $message]),
            'ListValue' => JsonValue::fromMessage(['list_value' => $message]),
            // Protobuf's JSON form writes 64-bit integers as strings and bytes in base64.
            'Int64Value' => (string) $message['value'],
            'UInt64Value' => sprintf('%u', (string) $message['value']),
            'BytesValue' => base64_encode((string) $message['value']),
            'FloatValue', 'DoubleValue' => JsonValue::number((float) $message['value']),
            default => $message['value'],
        };
    }
}
