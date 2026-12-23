<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

/**
 * The headers of one stream, which may arrive in several frames.
 *
 * @internal
 */
final readonly class HeaderBlock
{
    public function __construct(
        public int $stream,
        public string $bytes,
        private int $flags,
    ) {}

    public function with(string $bytes): self
    {
        return new self($this->stream, $this->bytes . $bytes, $this->flags);
    }

    public function endsStream(): bool
    {
        return ($this->flags & Frame::END_STREAM) !== 0;
    }
}
