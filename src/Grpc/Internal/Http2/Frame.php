<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Grpc\Internal\MalformedMessage;

/**
 * One HTTP/2 frame (RFC 9113, section 4).
 *
 * @internal
 */
final readonly class Frame
{
    public const int DATA = 0;
    public const int HEADERS = 1;
    public const int RST_STREAM = 3;
    public const int SETTINGS = 4;
    public const int PING = 6;
    public const int GOAWAY = 7;
    public const int WINDOW_UPDATE = 8;
    public const int CONTINUATION = 9;

    public const int END_STREAM = 0x1;
    public const int ACK = 0x1;
    public const int END_HEADERS = 0x4;
    private const int PADDED = 0x8;
    private const int PRIORITY = 0x20;

    /** Error code of a stream that is given up. */
    public const int CANCEL = 8;

    private const int HEADER_BYTES = 9;

    private function __construct(
        public int $type,
        public int $flags,
        public int $stream,
        public string $payload,
    ) {}

    public static function encode(int $type, int $flags, int $stream, string $payload): string
    {
        return substr(pack('N', strlen($payload)), 1) . chr($type) . chr($flags) . pack('N', $stream) . $payload;
    }

    /**
     * Reads the frame at `$offset` and moves it past the frame. Null when the frame has not arrived completely.
     */
    public static function read(string $bytes, int &$offset): ?self
    {
        if ((strlen($bytes) - $offset) < self::HEADER_BYTES) {
            return null;
        }
        /** @var array{high: int, low: int, type: int, flags: int, stream: int} $header */
        $header = unpack('Chigh/nlow/Ctype/Cflags/Nstream', $bytes, $offset);
        $length = ($header['high'] << 16) | $header['low'];
        // Longer frames were never allowed: hand the start over, so the caller sees that this is no HTTP/2 peer
        $available = strlen($bytes) - $offset - self::HEADER_BYTES;
        if ($available < $length && $length <= 16_384) {
            return null;
        }
        $payload = $length <= 16_384
            ? substr($bytes, $offset + self::HEADER_BYTES, $length)
            : str_repeat("\x00", 16_385);
        $offset += self::HEADER_BYTES + strlen($payload);

        return new self($header['type'], $header['flags'], $header['stream'] & 0x7FFF_FFFF, $payload);
    }

    public function has(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    /**
     * The payload of a data or header frame without its padding and priority.
     *
     * @throws MalformedMessage
     */
    public function content(): string
    {
        $start = 0;
        $padding = 0;
        if ($this->has(self::PADDED)) {
            $padding = ord($this->payload[0] ?? "\x00");
            $start = 1;
        }
        if ($this->type === self::HEADERS && $this->has(self::PRIORITY)) {
            $start += 5;
        }
        $length = strlen($this->payload) - $start - $padding;

        return $length < 0
            ? throw new MalformedMessage('A frame has more padding than content')
            : substr($this->payload, $start, $length);
    }

    /**
     * The number a frame such as `WINDOW_UPDATE` or `GOAWAY` starts with.
     *
     * @throws MalformedMessage
     */
    public function number(): int
    {
        if (strlen($this->payload) < 4) {
            throw new MalformedMessage('A frame is cut off');
        }
        /** @var array{1: int} $number */
        $number = unpack('N', $this->payload);

        return $number[1];
    }
}
