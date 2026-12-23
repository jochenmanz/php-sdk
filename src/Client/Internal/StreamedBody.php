<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Psr\Http\Message\StreamInterface;

/**
 * The body of a {@see StreamedCall}: hands out what has arrived and waits only when there is nothing.
 *
 * @internal
 */
// @mago-expect lint:too-many-methods — PSR-7 decides on them
final class StreamedBody implements StreamInterface
{
    private string $buffer = '';
    private int $position = 0;

    /**
     * @param (\Closure(): (string|false))|null $next waits for the next piece, `false` at the end; `null` once it has
     *                                                ended or was closed
     * @param \Closure(): void $end closes the connection; may be called more than once
     */
    public function __construct(
        private ?\Closure $next,
        private readonly \Closure $end,
    ) {}

    public function __destruct()
    {
        $this->close();
    }

    #[\Override]
    public function read(int $length): string
    {
        if ($length < 0) {
            throw new \RuntimeException('Cannot read less than nothing');
        }
        if ($length > 0 && $this->buffer === '') {
            $this->fill();
        }
        $piece = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($piece));
        $this->position += strlen($piece);

        return $piece;
    }

    private function fill(): void
    {
        $piece = $this->next === null ? false : ($this->next)();
        if ($piece === false) {
            $this->next = null;
            ($this->end)();
        }
        $this->buffer .= (string) $piece;
    }

    #[\Override]
    public function getContents(): string
    {
        while ($this->next !== null) {
            $this->fill();
        }

        return $this->read(strlen($this->buffer));
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->getContents();
    }

    #[\Override]
    public function eof(): bool
    {
        return $this->next === null && $this->buffer === '';
    }

    #[\Override]
    public function tell(): int
    {
        return $this->position;
    }

    /** Ends the call too. */
    #[\Override]
    public function close(): void
    {
        $this->next = null;
        $this->buffer = '';
        ($this->end)();
    }

    #[\Override]
    public function detach()
    {
        $this->close();

        return null;
    }

    #[\Override]
    public function getSize(): ?int
    {
        return null;
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return false;
    }

    #[\Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('A streamed answer cannot be rewound');
    }

    #[\Override]
    public function rewind(): void
    {
        $this->seek(0);
    }

    #[\Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[\Override]
    public function write(string $string): int
    {
        throw new \RuntimeException('A streamed answer cannot be written to');
    }

    #[\Override]
    public function isReadable(): bool
    {
        return true;
    }

    #[\Override]
    public function getMetadata(?string $key = null): ?array
    {
        return $key === null ? [] : null;
    }
}
