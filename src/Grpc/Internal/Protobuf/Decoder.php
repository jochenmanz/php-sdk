<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Protobuf;

use Dapr\Grpc\Internal\MalformedMessage;
use InvalidArgumentException;

/**
 * Decodes protobuf messages into arrays; see {@see \Dapr\Grpc\Internal\Codec} for the form of the arrays.
 *
 * Nested messages are decoded in place, by offset, so that large ones are not copied at every level.
 *
 * @phpstan-import-type Field from \Dapr\Grpc\Internal\Codec
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect — one branch per kind of field and type
final class Decoder
{
    /**
     * Messages within messages. PHP crashes while it frees arrays that are nested too deeply. A level of JSON takes two or
     * three messages, so this admits about what `json_decode()` does.
     */
    private const int DEEPEST = 1_536;

    private int $depth = 0;

    /** @var array<string, array<string, mixed>> default field values per message */
    private array $defaults = [];

    /**
     * @param array<string, array<int, Field>> $messages
     */
    public function __construct(
        private readonly array $messages,
    ) {}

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
     * @return array<string, mixed>
     *
     * @mago-expect lint:halstead — one loop over the fields, because a call per field is slow on long histories
     */
    private function decodeRange(string $message, string $bytes, int $offset, int $end): array
    {
        $fields = $this->messages[$message] ?? throw new InvalidArgumentException("Unknown message {$message}");
        $value = $this->defaultsOf($message);
        $groups = [];
        while ($offset < $end) {
            [$number, $wireType, $length] = WireFormat::readField($bytes, $offset, $end);
            $field = $fields[$number] ?? null;
            if ($field === null) {
                $offset = WireFormat::skip($wireType, $bytes, $offset, $length);
                continue;
            }
            [$name, $type, $shape] = $field;
            self::checkWireType($wireType, $type, $shape);
            $group = $field[3] ?? null;
            if ($group !== null) {
                unset($value[$groups[$group] ?? $name]); // the last member of a oneof counts
                $groups[$group] = $name;
            }
            if ($shape === '' || $shape === 'optional') {
                // @mago-expect analysis:mixed-assignment — a value of the field's type
                $value[$name] = $this->decodeValue($type, $bytes, $offset, $length);
                continue;
            }
            // Append in place, because a copy per item takes quadratic time on long histories.
            /** @var array<string, array<array-key, mixed>> $value */
            if ($shape === 'list' && $wireType === WireFormat::LENGTH_DELIMITED && WireFormat::isNumeric($type)) {
                $this->appendPacked($value[$name], $type, $bytes, $offset, $offset + $length);
                continue;
            }
            if ($shape === 'list') {
                $value[$name][] = $this->decodeValue($type, $bytes, $offset, $length);
                continue;
            }
            [$key, $entry] = $this->decodeEntry($shape, $type, $bytes, $offset, $offset + $length);
            $value[$name][$key] = $entry;
            $offset += $length;
        }

        return $offset === $end ? $value : throw new MalformedMessage("{$message} is truncated");
    }

    /**
     * Appends the numbers of a packed list.
     *
     * @param array<array-key, mixed> $items
     */
    private function appendPacked(array &$items, string $type, string $bytes, int &$offset, int $end): void
    {
        while ($offset < $end) {
            $items[] = $this->decodeValue($type, $bytes, $offset, 0);
        }
        if ($offset !== $end) {
            throw new MalformedMessage('Truncated packed value');
        }
    }

    /**
     * @return array{array-key, mixed}
     */
    private function decodeEntry(string $keyType, string $type, string $bytes, int $offset, int $end): array
    {
        /** @var array{array-key, mixed} $entry */
        $entry = [self::zero($keyType), $type[0] === '@' ? $this->defaultsOf(substr($type, 1)) : self::zero($type)];
        while ($offset < $end) {
            [$number, $wire, $length] = WireFormat::readField($bytes, $offset, $end);
            if ($number !== 1 && $number !== 2) {
                $offset = WireFormat::skip($wire, $bytes, $offset, $length);
                continue;
            }
            $fieldType = $number === 1 ? $keyType : $type;
            self::checkWireType($wire, $fieldType, '');
            $entry[$number - 1] = $this->decodeValue($fieldType, $bytes, $offset, $length);
        }
        if ($offset !== $end) {
            throw new MalformedMessage('Truncated map entry');
        }

        /** @var array{array-key, mixed} $entry */
        return $entry;
    }

    private static function checkWireType(int $wire, string $type, string $shape): void
    {
        if ($shape === 'list' && $wire === WireFormat::LENGTH_DELIMITED) {
            return;
        }
        $isMap = $shape !== '' && $shape !== 'optional' && $shape !== 'list';
        if ($wire !== ($isMap ? WireFormat::LENGTH_DELIMITED : WireFormat::of($type))) {
            throw new MalformedMessage("Unexpected wire type for {$type}");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeNested(string $message, string $bytes, int $offset, int $end): array
    {
        if ($this->depth >= self::DEEPEST) {
            throw new MalformedMessage("{$message} is nested too deeply");
        }
        $this->depth++;
        try {
            return $this->decodeRange($message, $bytes, $offset, $end);
        } finally {
            $this->depth--;
        }
    }

    private function decodeValue(string $type, string $bytes, int &$offset, int $length): mixed
    {
        if ($type === 'string' || $type === 'bytes') {
            $offset += $length;

            return substr($bytes, $offset - $length, $length);
        }
        if ($type[0] === '@') {
            $offset += $length;

            return $this->decodeNested(substr($type, 1), $bytes, $offset - $length, $offset);
        }
        $fixed = WireFormat::FIXED[$type] ?? null;
        if ($fixed === null) {
            $number = WireFormat::readVarint($bytes, $offset);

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
