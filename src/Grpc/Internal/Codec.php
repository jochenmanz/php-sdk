<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

use Dapr\Grpc\Internal\Protobuf\Decoder;
use Dapr\Grpc\Internal\Protobuf\Encoder;
use InvalidArgumentException;

/**
 * Encodes and decodes protobuf messages as PHP arrays using {@see Schema}, eliminating generated message classes and
 * any dependency on `google/protobuf`.
 *
 * Arrays map proto field names to values. Decoded scalars, lists, and maps are always populated with their default
 * values when omitted on the wire; submessages, `optional`, and `oneof` fields appear only when present. Unknown
 * fields are skipped per the protobuf spec. On encode, missing or `null` fields are omitted, and unknown keys throw.
 *
 * @phpstan-type Field array{0: string, 1: string, 2: string, 3?: int}
 *
 * @internal
 */
final readonly class Codec
{
    private Encoder $encoder;

    private Decoder $decoder;

    /**
     * @param array<string, array<int, Field>> $messages message name => [field number => [name, type, shape]]
     */
    // @mago-expect analysis:invalid-parameter-default-value — the constant is too large for the analyzer to infer
    public function __construct(array $messages = Schema::MESSAGES)
    {
        $this->encoder = new Encoder($messages);
        $this->decoder = new Decoder($messages);
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @throws InvalidArgumentException when `$value` does not match the message schema
     */
    public function encode(string $message, array $value): string
    {
        return $this->encoder->encode($message, $value);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws MalformedMessage when the bytes cannot be decoded as this message
     */
    public function decode(string $message, string $bytes): array
    {
        return $this->decoder->decode($message, $bytes);
    }
}
