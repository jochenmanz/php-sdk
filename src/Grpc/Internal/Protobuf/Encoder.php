<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Protobuf;

use InvalidArgumentException;

/**
 * Encodes arrays as protobuf messages; see {@see \Dapr\Grpc\Internal\Codec} for the form of the arrays.
 *
 * @phpstan-import-type Field from \Dapr\Grpc\Internal\Codec
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one branch per kind of field and type
final class Encoder
{
    /** @var array<string, array<string, int>> field numbers by message and name */
    private array $numbers = [];

    /**
     * @param array<string, array<int, Field>> $messages
     */
    public function __construct(
        private readonly array $messages,
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @throws InvalidArgumentException when `$value` does not match the message schema
     */
    public function encode(string $message, array $value): string
    {
        $fields = $this->messages[$message] ?? throw new InvalidArgumentException("Unknown message {$message}");
        $this->numbers[$message] ??= array_flip(array_map(static fn(array $field): string => $field[0], $fields));
        $numbers = $this->numbers[$message];
        $sorted = [];
        $groups = [];
        // @mago-expect analysis:mixed-assignment — field values are checked by their type below
        foreach ($value as $name => $content) {
            $number = $numbers[$name] ?? throw new InvalidArgumentException("{$message} has no field {$name}");
            if ($content !== null) {
                $group = $fields[$number][3] ?? null;
                if ($group !== null) {
                    if (array_key_exists($group, $groups)) {
                        throw new InvalidArgumentException("Only one member of a {$message} oneof can be set");
                    }
                    $groups[$group] = true;
                }
                $sorted[$number] = $this->encodeField($message, $number, $fields[$number], $content);
            }
        }
        ksort($sorted);

        return implode('', $sorted);
    }

    /**
     * @param Field $field
     */
    private function encodeField(string $message, int $number, array $field, mixed $content): string
    {
        [$name, $type, $shape] = $field;
        if ($shape === '') {
            return in_array($content, ['', 0, 0.0, false], true) ? '' : $this->encodeValue($number, $type, $content);
        }
        if ($shape === 'optional') {
            return $this->encodeValue($number, $type, $content);
        }
        if (!is_array($content)) {
            throw new InvalidArgumentException("{$message}.{$name} must be an array");
        }
        if ($shape !== 'list') {
            $entries = '';
            // @mago-expect analysis:mixed-assignment — map values are checked by their type below
            foreach ($content as $key => $entry) {
                $bytes =
                    $this->encodeValue(1, $shape, $shape === 'string' ? (string) $key : $key)
                    . $this->encodeValue(2, $type, $entry);
                $entries .= WireFormat::delimited($number, $bytes);
            }

            return $entries;
        }
        if (WireFormat::isNumeric($type)) {
            $packed = implode('', array_map(static fn(mixed $item): string => self::encodeScalar(
                $type,
                $item,
            ), $content));

            return $packed === '' ? '' : WireFormat::delimited($number, $packed);
        }

        return implode('', array_map(fn(mixed $item): string => $this->encodeValue($number, $type, $item), $content));
    }

    private function encodeValue(int $number, string $type, mixed $content): string
    {
        if ($type[0] === '@') {
            return is_array($content)
                ? WireFormat::delimited($number, $this->encode(substr($type, 1), $content))
                : throw new InvalidArgumentException("Field {$number} must be an array for {$type}");
        }
        if ($type === 'string' || $type === 'bytes') {
            if (!is_string($content) || $type === 'string' && !mb_check_encoding($content, 'UTF-8')) {
                throw new InvalidArgumentException("Field {$number} must be a valid {$type}");
            }

            return WireFormat::delimited($number, $content);
        }

        return WireFormat::varint(($number << 3) | WireFormat::of($type)) . self::encodeScalar($type, $content);
    }

    private static function encodeScalar(string $type, mixed $content): string
    {
        if (!is_int($content) && !is_float($content) && !is_bool($content)) {
            throw new InvalidArgumentException("A {$type} field cannot hold " . get_debug_type($content));
        }

        $fixed = WireFormat::FIXED[$type] ?? null;

        return $fixed === null ? WireFormat::varint((int) $content) : pack($fixed[1], $content);
    }
}
