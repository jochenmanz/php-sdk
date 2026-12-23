<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Grpc\Internal\InsufficientStreamCapacity;
use Dapr\Grpc\Internal\MalformedMessage;

/**
 * What the server permits the client to send (RFC 9113, section 6.5.2), with the protocol's defaults until it says so.
 *
 * @internal
 */
final class PeerSettings
{
    private const int MAX_CONCURRENT_STREAMS = 3;
    private const int INITIAL_WINDOW_SIZE = 4;
    private const int MAX_FRAME_SIZE = 5;

    /** A setting is a 16-bit ID and a 32-bit value. */
    private const int ENTRY_BYTES = 6;

    private const int LARGEST_FRAME_SIZE = 0xFF_FFFF;

    public private(set) int $maxStreams = PHP_INT_MAX;

    /** Send window of a new stream. */
    public private(set) int $streamWindow = Frame::DEFAULT_WINDOW;

    public private(set) int $frameSize = Frame::DEFAULT_SIZE;

    private int $requiredStreams = 0;

    /**
     * Returns the settings of a SETTINGS frame as pairs of ID and value, in the order in which they apply. An
     * acknowledgement has none.
     *
     * @return list<array{int, int}>
     *
     * @throws MalformedMessage
     */
    public static function read(Frame $frame): array
    {
        if (
            $frame->stream !== 0
            || (strlen($frame->payload) % self::ENTRY_BYTES) !== 0
            || $frame->has(Frame::ACK) && $frame->payload !== ''
        ) {
            throw new MalformedMessage('Invalid SETTINGS frame');
        }

        return array_map(
            static function (string $entry): array {
                /** @var array{id: int, value: int} $setting */
                $setting = unpack('nid/Nvalue', $entry);

                return [$setting['id'], $setting['value']];
            },
            str_split($frame->payload, self::ENTRY_BYTES),
        );
    }

    /**
     * Applies one setting; the ones that do not concern the client are ignored.
     *
     * @throws MalformedMessage when the value is out of range
     */
    public function apply(int $id, int $value): void
    {
        match ($id) {
            self::MAX_CONCURRENT_STREAMS => $this->maxStreams = $value,
            self::INITIAL_WINDOW_SIZE => $this->streamWindow = $value <= Frame::LARGEST_NUMBER
                ? $value
                : throw new MalformedMessage('Invalid initial window size'),
            self::MAX_FRAME_SIZE => $this->frameSize =
                $value >= Frame::DEFAULT_SIZE && $value <= self::LARGEST_FRAME_SIZE
                    ? $value
                    : throw new MalformedMessage('Invalid maximum frame size'),
            default => null,
        };
    }

    /**
     * Sets how many concurrent streams the session needs, for this and every later check.
     *
     * @throws InsufficientStreamCapacity
     */
    public function requireStreams(int $minimum): void
    {
        $this->requiredStreams = $minimum;
        $this->checkCapacity();
    }

    /**
     * @throws InsufficientStreamCapacity when the server permits fewer streams than the session needs
     */
    public function checkCapacity(): void
    {
        if ($this->maxStreams < $this->requiredStreams) {
            throw new InsufficientStreamCapacity(
                "This session needs {$this->requiredStreams} concurrent HTTP/2 streams, the peer permits {$this->maxStreams}",
            );
        }
    }
}
