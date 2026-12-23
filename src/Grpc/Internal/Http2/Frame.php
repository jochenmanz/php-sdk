<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Grpc\Internal\MalformedMessage;

/**
 * Represents a single HTTP/2 frame (RFC 9113, section 4).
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

    /** Error code sent when cancelling a stream. */
    public const int CANCEL = 8;

    /** Largest payload and flow-control window until SETTINGS say otherwise. */
    public const int DEFAULT_SIZE = 16_384;
    public const int DEFAULT_WINDOW = 65_535;

    /** Stream IDs and windows are 31-bit numbers. */
    public const int LARGEST_NUMBER = 0x7FFF_FFFF;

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
     * Reads the frame at `$offset` and advances `$offset` past it. Returns `null` if incomplete.
     */
    public static function read(string $bytes, int &$offset): ?self
    {
        if ((strlen($bytes) - $offset) < self::HEADER_BYTES) {
            return null;
        }
        /** @var array{high: int, low: int, type: int, flags: int, stream: int} $header */
        $header = unpack('Chigh/nlow/Ctype/Cflags/Nstream', $bytes, $offset);
        $length = ($header['high'] << 16) | $header['low'];
        // Frames larger than 16 KiB were never negotiated; yield a sentinel so the caller rejects non-HTTP/2 peers.
        $available = strlen($bytes) - $offset - self::HEADER_BYTES;
        if ($available < $length && $length <= self::DEFAULT_SIZE) {
            return null;
        }
        $payload = $length <= self::DEFAULT_SIZE
            ? substr($bytes, $offset + self::HEADER_BYTES, $length)
            : str_repeat("\x00", self::DEFAULT_SIZE + 1);
        $offset += self::HEADER_BYTES + strlen($payload);

        return new self($header['type'], $header['flags'], $header['stream'] & self::LARGEST_NUMBER, $payload);
    }

    /** SETTINGS can reduce an existing send window below zero. */
    public static function adjustWindow(int $window, int $delta): int
    {
        if (($window + $delta) > self::LARGEST_NUMBER) {
            throw new MalformedMessage('Flow-control window overflow');
        }

        return $window + $delta;
    }

    public function has(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    /**
     * Returns the DATA or HEADERS payload without padding or priority fields.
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
     * Reads the leading 32-bit integer from frames such as `WINDOW_UPDATE` or `GOAWAY`.
     *
     * @throws MalformedMessage
     */
    public function number(): int
    {
        if (strlen($this->payload) < 4) {
            throw new MalformedMessage('Truncated HTTP/2 frame');
        }
        /** @var array{1: int} $number */
        $number = unpack('N', $this->payload);

        return $number[1];
    }
}
