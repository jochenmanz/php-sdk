<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Grpc\Internal\MalformedMessage;

/**
 * A stream's HPACK header block, put together from a `HEADERS` frame and the `CONTINUATION` frames after it.
 *
 * @internal
 */
final readonly class HeaderBlock
{
    private const int LARGEST = 1 << 18;

    private function __construct(
        public int $stream,
        public string $bytes,
        public bool $endsStream,
        public bool $isComplete,
    ) {}

    public static function start(Frame $headers): self
    {
        return new self(
            $headers->stream,
            $headers->content(),
            $headers->has(Frame::END_STREAM),
            $headers->has(Frame::END_HEADERS),
        );
    }

    /**
     * @throws MalformedMessage when the block becomes too large
     */
    public function with(Frame $continuation): self
    {
        $bytes = $this->bytes . $continuation->payload;
        if (strlen($bytes) > self::LARGEST) {
            throw new MalformedMessage('Header block exceeds maximum size');
        }

        return new self($this->stream, $bytes, $this->endsStream, $continuation->has(Frame::END_HEADERS));
    }
}
