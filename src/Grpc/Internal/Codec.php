<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

use InvalidArgumentException;

/**
 * Encodes and decodes protobuf messages as PHP arrays using {@see Schema}, eliminating generated message classes and
 * any dependency on `google/protobuf`.
 *
 * Arrays map proto field names to values. Decoded scalars, lists, and maps are always populated with their default
 * values when omitted on the wire; submessages, `optional`, and `oneof` fields appear only when present. Unknown
 * fields are skipped per the protobuf spec. On encode, missing or `null` fields are omitted, and unknown keys throw.
 *
 * @phpstan-type Field array{string, string, string}
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one branch per protobuf wire type and field cardinality
// @mago-expect lint:kan-defect,too-many-methods — separate methods per wire type and field cardinality
final class Codec
{
    private const int VARINT = 0;
    private const int FIXED64 = 1;
    private const int LENGTH_DELIMITED = 2;
    private const int FIXED32 = 5;

    /** Wire type and `pack()` format for fixed-width (non-varint) types. */
    private const array FIXED = [
        'double' => [self::FIXED64, 'e', 8],
        'fixed64' => [self::FIXED64, 'P', 8],
        'float' => [self::FIXED32, 'g', 4],
        'fixed32' => [self::FIXED32, 'V', 4],
    ];

    /** @var array<string, array<string, mixed>> default field values per message */
    private array $defaults = [];

    /** @var array<string, array<string, int>> field numbers by message and name */
    private array $numbers = [];

    /**
     * @param array<string, array<int, Field>> $messages message name => [field number => [name, type, shape]]
     */
    public function __construct(
        private readonly array $messages = Schema::MESSAGES,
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
        // @mago-expect analysis:mixed-assignment — field values are checked by their type below
        foreach ($value as $name => $content) {
            $number = $numbers[$name] ?? throw new InvalidArgumentException("{$message} has no field {$name}");
            if ($content !== null) {
                $sorted[$number] = $this->encodeField($message, $number, $fields[$number], $content);
            }
        }
        ksort($sorted);

        return implode('', $sorted);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws MalformedMessage when the bytes cannot be decoded as this message
     */
    public function decode(string $message, string $bytes): array
    {
        return $this->decodeRange($message, $bytes, 0, strlen($bytes));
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
                $entries .= self::delimited($number, $bytes);
            }

            return $entries;
        }
        if (self::isPacked($type)) {
            $packed = implode('', array_map(static fn(mixed $item): string => self::encodeScalar(
                $type,
                $item,
            ), $content));

            return $packed === '' ? '' : self::delimited($number, $packed);
        }

        return implode('', array_map(fn(mixed $item): string => $this->encodeValue($number, $type, $item), $content));
    }

    private function encodeValue(int $number, string $type, mixed $content): string
    {
        if ($type[0] === '@') {
            return is_array($content)
                ? self::delimited($number, $this->encode(substr($type, 1), $content))
                : throw new InvalidArgumentException("Field {$number} must be an array for {$type}");
        }
        if ($type === 'string' || $type === 'bytes') {
            if (!is_string($content) || $type === 'string' && !mb_check_encoding($content, 'UTF-8')) {
                throw new InvalidArgumentException("Field {$number} must be a valid {$type}");
            }

            return self::delimited($number, $content);
        }
        $wireType = self::FIXED[$type][0] ?? self::VARINT;

        return self::varint(($number << 3) | $wireType) . self::encodeScalar($type, $content);
    }

    private static function encodeScalar(string $type, mixed $content): string
    {
        if (!is_int($content) && !is_float($content) && !is_bool($content)) {
            throw new InvalidArgumentException("A {$type} field cannot hold " . get_debug_type($content));
        }

        $fixed = self::FIXED[$type] ?? null;

        return $fixed === null ? self::varint((int) $content) : pack($fixed[1], $content);
    }

    private static function delimited(int $number, string $bytes): string
    {
        return self::varint(($number << 3) | self::LENGTH_DELIMITED) . self::varint(strlen($bytes)) . $bytes;
    }

    private static function varint(int $value): string
    {
        $bytes = '';
        while ($value < 0 || $value > 0x7F) {
            $bytes .= chr(($value & 0x7F) | 0x80);
            // Logical right shift (zero-fill): PHP's `>>` is arithmetic, and negative varints span 10 two's-complement bytes.
            $value = ($value >> 7) & 0x01FF_FFFF_FFFF_FFFF;
        }

        return $bytes . chr($value);
    }

    private static function isPacked(string $type): bool
    {
        return $type !== 'string' && $type !== 'bytes' && $type[0] !== '@';
    }

    /**
     * @return array<string, mixed>
     *
     * @mago-expect lint:halstead,no-else-clause — append in place to avoid quadratic copies on long histories
     */
    private function decodeRange(string $message, string $bytes, int $offset, int $end): array
    {
        $fields = $this->messages[$message] ?? throw new InvalidArgumentException("Unknown message {$message}");
        $value = $this->defaultsOf($message);
        while ($offset < $end) {
            $tag = self::readVarint($bytes, $offset);
            $wireType = $tag & 7;
            $length = $wireType === self::LENGTH_DELIMITED ? self::readVarint($bytes, $offset) : 0;
            if ($length < 0 || $length > ($end - $offset)) {
                throw new MalformedMessage("{$message} is truncated");
            }
            $field = $fields[$tag >> 3] ?? null;
            if ($field === null) {
                $offset = self::skip($wireType, $bytes, $offset, $length);
                continue;
            }
            [$name, $type, $shape] = $field;
            if ($shape === '' || $shape === 'optional') {
                // @mago-expect analysis:mixed-assignment — a value of the field's type
                $value[$name] = $this->decodeValue($type, $bytes, $offset, $length);
                continue;
            }
            // Append in place to avoid quadratic array copies on long histories.
            /** @var array<string, array<array-key, mixed>> $value */
            if ($shape !== 'list') {
                [$key, $entry] = $this->decodeEntry($shape, $type, $bytes, $offset, $offset + $length);
                $value[$name][$key] = $entry;
                $offset += $length;
            } elseif ($wireType === self::LENGTH_DELIMITED && self::isPacked($type)) {
                for ($last = $offset + $length; $offset < $last;) {
                    $value[$name][] = $this->decodeValue($type, $bytes, $offset, 0);
                }
            } else {
                $value[$name][] = $this->decodeValue($type, $bytes, $offset, $length);
            }
        }

        return $offset === $end ? $value : throw new MalformedMessage("{$message} is truncated");
    }

    /**
     * @return array{array-key, mixed}
     */
    private function decodeEntry(string $keyType, string $type, string $bytes, int $offset, int $end): array
    {
        /** @var array{array-key, mixed} $entry */
        $entry = [self::zero($keyType), $type[0] === '@' ? $this->defaultsOf(substr($type, 1)) : self::zero($type)];
        while ($offset < $end) {
            $tag = self::readVarint($bytes, $offset);
            $length = ($tag & 7) === self::LENGTH_DELIMITED ? self::readVarint($bytes, $offset) : 0;
            if ($length < 0 || $length > ($end - $offset)) {
                throw new MalformedMessage('Truncated map entry');
            }
            $isKey = ($tag >> 3) === 1;
            $entry[$isKey ? 0 : 1] = $this->decodeValue($isKey ? $keyType : $type, $bytes, $offset, $length);
        }

        /** @var array{array-key, mixed} $entry */
        return $entry;
    }

    private function decodeValue(string $type, string $bytes, int &$offset, int $length): mixed
    {
        if ($type === 'string' || $type === 'bytes') {
            $offset += $length;

            return substr($bytes, $offset - $length, $length);
        }
        if ($type[0] === '@') {
            $offset += $length;

            return $this->decodeRange(substr($type, 1), $bytes, $offset - $length, $offset);
        }
        $fixed = self::FIXED[$type] ?? null;
        if ($fixed === null) {
            $number = self::readVarint($bytes, $offset);

            return $type === 'bool' ? $number !== 0 : $number;
        }
        [, $format, $size] = $fixed;
        if (($offset + $size) > strlen($bytes)) {
            throw new MalformedMessage("Truncated {$type} value");
        }
        $offset += $size;

        /** @var array{1: int|float} $unpacked */
        $unpacked = unpack($format, $bytes, $offset - $size);

        return $unpacked[1];
    }

    private static function readVarint(string $bytes, int &$offset): int
    {
        $value = 0;
        for ($shift = 0; $shift < 70; $shift += 7) {
            $byte = ord($bytes[$offset] ?? throw new MalformedMessage('Truncated varint'));
            $offset++;
            $value |= ($byte & 0x7F) << $shift;
            if ($byte < 0x80) {
                return $value;
            }
        }

        throw new MalformedMessage('Varint exceeds maximum length');
    }

    private static function skip(int $wireType, string $bytes, int $offset, int $length): int
    {
        if ($wireType === self::VARINT) {
            self::readVarint($bytes, $offset);

            return $offset;
        }

        return $offset
        + match ($wireType) {
            self::FIXED64 => 8,
            self::LENGTH_DELIMITED => $length,
            self::FIXED32 => 4,
            default => throw new MalformedMessage("Unknown wire type {$wireType}"),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultsOf(string $message): array
    {
        if (!array_key_exists($message, $this->defaults)) {
            $defaults = [];
            foreach ($this->messages[$message] as [$name, $type, $shape]) {
                if ($shape === 'optional') {
                    continue;
                }
                $defaults[$name] = $shape === '' ? self::zero($type) : [];
            }
            $this->defaults[$message] = $defaults;
        }

        return $this->defaults[$message];
    }

    private static function zero(string $type): string|int|float|bool
    {
        return match ($type) {
            'string', 'bytes' => '',
            'bool' => false,
            'double', 'float' => 0.0,
            default => 0,
        };
    }
}
