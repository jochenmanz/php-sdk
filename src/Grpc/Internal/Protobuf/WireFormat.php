<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Protobuf;

use Dapr\Grpc\Internal\MalformedMessage;

/**
 * Reads and writes the parts of protobuf's wire format that do not depend on a message: varints, tags and lengths.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — every malformed number is refused with its reason
final class WireFormat
{
    public const int VARINT = 0;
    public const int FIXED64 = 1;
    public const int LENGTH_DELIMITED = 2;
    public const int FIXED32 = 5;

    /** Wire type, `pack()` format and size of the types that are not varints. */
    public const array FIXED = [
        'double' => [self::FIXED64, 'e', 8],
        'fixed64' => [self::FIXED64, 'P', 8],
        'float' => [self::FIXED32, 'g', 4],
        'fixed32' => [self::FIXED32, 'V', 4],
    ];

    /**
     * Wire type of a single value.
     */
    public static function of(string $type): int
    {
        return self::FIXED[$type][0] ?? (self::isNumeric($type) ? self::VARINT : self::LENGTH_DELIMITED);
    }

    /**
     * Whether the values are numbers or booleans, whose lists are packed into one field.
     */
    public static function isNumeric(string $type): bool
    {
        return $type !== 'string' && $type !== 'bytes' && $type[0] !== '@';
    }

    /**
     * Encodes a varint.
     */
    public static function varint(int $value): string
    {
        $bytes = '';
        while ($value < 0 || $value > 0x7F) {
            $bytes .= chr(($value & 0x7F) | 0x80);
            // Logical right shift (zero-fill): PHP's `>>` is arithmetic, and negative varints span 10 two's-complement bytes.
            $value = ($value >> 7) & 0x01FF_FFFF_FFFF_FFFF;
        }

        return $bytes . chr($value);
    }

    /**
     * Encodes a field whose content has a length.
     */
    public static function delimited(int $number, string $bytes): string
    {
        return self::varint(($number << 3) | self::LENGTH_DELIMITED) . self::varint(strlen($bytes)) . $bytes;
    }

    /**
     * @throws MalformedMessage
     */
    public static function readVarint(string $bytes, int &$offset): int
    {
        $value = 0;
        for ($shift = 0; $shift < 70; $shift += 7) {
            $byte = ord($bytes[$offset] ?? throw new MalformedMessage('Truncated varint'));
            $offset++;
            if ($shift === 63 && $byte > 1) {
                throw new MalformedMessage('Varint overflow');
            }
            $value |= ($byte & 0x7F) << $shift;
            if ($byte < 0x80) {
                return $value;
            }
        }

        throw new MalformedMessage('Varint exceeds maximum length');
    }

    /**
     * Reads the tag of a field, and the length if it is delimited.
     *
     * @return array{int, int, int} field number, wire type and length
     *
     * @throws MalformedMessage
     */
    public static function readField(string $bytes, int &$offset, int $end): array
    {
        $tag = self::readVarint($bytes, $offset);
        if ($tag < 8 || $tag > 0xFFFF_FFFF) {
            throw new MalformedMessage('Invalid protobuf field number');
        }
        $wire = $tag & 7;
        $length = $wire === self::LENGTH_DELIMITED ? self::readVarint($bytes, $offset) : 0;
        if ($length < 0 || $length > ($end - $offset)) {
            throw new MalformedMessage('Truncated protobuf field');
        }

        return [$tag >> 3, $wire, $length];
    }

    /**
     * Returns the offset after a field of no interest.
     *
     * @throws MalformedMessage
     */
    public static function skip(int $wireType, string $bytes, int $offset, int $length): int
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
}
