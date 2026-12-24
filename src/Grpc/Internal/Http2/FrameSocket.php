<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Closure;
use Dapr\Grpc\Internal\MalformedMessage;
use Generator;

/**
 * Sends and receives HTTP/2 frames over a non-blocking stream socket, starting with the preface of each side.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per way a socket can end
final class FrameSocket
{
    private const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    /** @var resource|null null once closed */
    private $socket;

    /** Whether the peer has sent its preface, a SETTINGS frame. */
    private bool $isGreeted = false;

    private string $incoming = '';

    /** Whether the last read stopped at the limit, so that more may be buffered where stream_select() cannot see it. */
    private bool $hasMore = false;

    private string $outgoing = self::PREFACE;

    /** Bytes of answers and credits queued since the peer last read everything. */
    private int $unreadAnswers = 0;

    /** Whether the peer has closed the socket or a write failed. Bytes received before may remain to be read. */
    private bool $hasEnded = false;

    /**
     * Bytes to collect in one go. A peer that sends as fast as they are read would otherwise never let go of the process.
     */
    private const int LARGEST_READ = 1 << 20;

    private const int LARGEST_BACKLOG = 1 << 20;

    /**
     * @param resource $socket a connected socket
     * @param string $peer names the other side in errors
     * @param Closure(): void|null $onClose
     */
    public function __construct(
        $socket,
        private readonly string $peer,
        private readonly ?Closure $onClose = null,
    ) {
        stream_set_blocking($socket, false);
        $this->socket = $socket;
    }

    /**
     * Whether nothing more is to come. After a failed write, what the peer has sent before still counts.
     */
    public function hasEnded(): bool
    {
        return $this->hasEnded && !$this->hasMore;
    }

    /**
     * Waits until the socket can be read, or written to if anything is left to send.
     *
     * @return array{bool, bool} whether to receive and whether to flush
     */
    public function wait(float $seconds): array
    {
        if ($this->socket === null) {
            return [false, false];
        }
        $readable = [$this->socket];
        $writable = $this->outgoing === '' ? [] : [$this->socket];
        $except = [];
        $wait = $this->hasMore ? 0 : (int) ($seconds * 1_000_000);
        // Signals interrupt stream_select() with a warning, which is not a failure.
        $ready = self::quietly(static function () use (&$readable, &$writable, &$except, $wait): int|false {
            return stream_select($readable, $writable, $except, 0, $wait);
        });
        $isReady = $ready !== false && $ready > 0;

        // Read even after a write failure, so that a trailing GOAWAY reason is captured.
        return [$this->hasEnded || $this->hasMore || $isReady && $readable !== [], $isReady && $writable !== []];
    }

    /**
     * Reads what has arrived, up to a limit, for {@see frames()}.
     */
    public function receive(): void
    {
        $socket = $this->socket;
        if ($socket === null) {
            return;
        }
        do {
            $bytes = self::quietly(static fn(): string|false => fread($socket, 262_144));
            $this->incoming .= (string) $bytes;
            $isAtEnd = $bytes === false || feof($socket);
            $this->hasMore = $bytes !== '' && !$isAtEnd;
        } while ($this->hasMore && strlen($this->incoming) < self::LARGEST_READ);
        $this->hasEnded = $this->hasEnded || $isAtEnd;
    }

    /**
     * Takes the complete frames out of what has been received.
     *
     * @return Generator<int, Frame>
     *
     * @throws MalformedMessage when the peer does not speak HTTP/2
     */
    public function frames(): Generator
    {
        $offset = 0;
        while (($frame = Frame::read($this->incoming, $offset)) !== null) {
            if (
                !$this->isGreeted && $frame->type !== Frame::SETTINGS
                || strlen($frame->payload) > Frame::DEFAULT_SIZE
            ) {
                throw new MalformedMessage(
                    "{$this->peer} does not speak gRPC. Is it the sidecar's gRPC port (DAPR_GRPC_PORT)?",
                );
            }
            $this->isGreeted = true;
            yield $frame;
        }
        $this->incoming = substr($this->incoming, $offset);
    }

    public function send(int $type, int $flags, int $stream, string $payload): void
    {
        $bytes = Frame::encode($type, $flags, $stream, $payload);
        $this->outgoing .= $bytes;
        $this->unreadAnswers += $type === Frame::DATA || $type === Frame::HEADERS ? 0 : strlen($bytes);
        $this->flush();
    }

    /**
     * Whether the peer makes us answer, but does not read the answers, which would pile up without end.
     */
    public function isIgnored(): bool
    {
        return $this->unreadAnswers > self::LARGEST_BACKLOG;
    }

    /**
     * Writes as much of the queued frames as the socket accepts.
     */
    public function flush(): void
    {
        while ($this->socket !== null && $this->outgoing !== '') {
            $socket = $this->socket;
            $bytes = $this->outgoing;
            $written = self::quietly(static fn(): int|false => fwrite($socket, $bytes));
            if ($written === false) {
                $this->hasEnded = true;
                $this->outgoing = '';

                return;
            }
            if ($written === 0) {
                return; // socket buffer full; retry when the socket is writable
            }
            $this->outgoing = substr($this->outgoing, $written);
        }
        $this->unreadAnswers = 0;
    }

    public function close(): void
    {
        if ($this->socket !== null) {
            fclose($this->socket);
            $this->socket = null;
            if ($this->onClose !== null) {
                ($this->onClose)();
            }
        }
    }

    /**
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     */
    private static function quietly(Closure $call): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
