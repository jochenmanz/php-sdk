<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Closure;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\MalformedMessage;
use GuzzleHttp\Promise\PromiseInterface;
use Throwable;

/**
 * Shares a connection among its streams. A new stream waits until the server permits one more, and all of them send
 * within the flow-control windows until they end, are reset or reach their deadline.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods — one method per event in the life of a stream
final class Multiplexer
{
    /** @var array<int, Stream> streams that have not ended, by ID */
    private array $streams = [];

    /** @var array<int, string> headers of the streams that wait for a slot, in creation order */
    private array $waiting = [];

    private int $nextId = 1;

    /** Bytes the server still accepts on the whole connection. */
    private int $sendWindow = Frame::DEFAULT_WINDOW;

    /**
     * @param Closure(PromiseInterface): void $wait drives the connection until the promise settles
     */
    public function __construct(
        private readonly FrameSocket $socket,
        private readonly PeerSettings $peer,
        private readonly Closure $wait,
    ) {}

    /**
     * @param string $headers encoded request headers
     * @param float|null $timeout total call timeout in seconds
     */
    public function open(string $headers, ?float $timeout): Stream
    {
        $stream = new Stream(
            $this->nextId,
            $this->peer->streamWindow,
            $timeout === null ? null : self::now() + $timeout,
            $this,
            $this->wait,
        );
        $this->nextId += 2;
        $this->streams[$stream->id] = $stream;
        $this->waiting[$stream->id] = $headers;
        $this->admit();

        return $stream;
    }

    /** Whether every stream ID has been used, so that further calls need a new connection. */
    public function isExhausted(): bool
    {
        return $this->nextId > Frame::LARGEST_NUMBER;
    }

    public function count(): int
    {
        return count($this->streams);
    }

    /**
     * Returns the stream a frame belongs to, or `null` if it has ended or the frame is about the connection.
     *
     * @throws MalformedMessage when the server cannot know the stream yet
     */
    public function find(int $id): ?Stream
    {
        if (array_key_exists($id, $this->waiting)) {
            throw new MalformedMessage('Frame for an unopened stream');
        }

        return $this->streams[$id] ?? null;
    }

    /**
     * Sends the headers of waiting streams while the server permits more.
     */
    public function admit(): void
    {
        while ($this->waiting !== [] && (count($this->streams) - count($this->waiting)) < $this->peer->maxStreams) {
            $id = array_key_first($this->waiting);
            $stream = $this->streams[$id];
            if ($stream->isLate(self::now())) {
                $this->expire();
                continue;
            }
            $headers = $this->waiting[$id];
            unset($this->waiting[$id]);
            $this->socket->send(Frame::HEADERS, Frame::END_HEADERS, $id, $headers);
            $this->push($stream);
        }
    }

    /**
     * Sends what the stream has queued, as far as the windows permit.
     */
    public function push(Stream $stream): void
    {
        if (array_key_exists($stream->id, $this->waiting)) {
            return;
        }
        while (($chunk = $stream->take(min($this->sendWindow, $this->peer->frameSize))) !== null) {
            [$bytes, $last] = $chunk;
            $this->sendWindow -= strlen($bytes);
            $this->socket->send(Frame::DATA, $last ? Frame::END_STREAM : 0, $stream->id, $bytes);
        }
    }

    public function pushAll(): void
    {
        foreach ($this->streams as $stream) {
            $this->push($stream);
        }
    }

    /** Adds to the send window of the whole connection. */
    public function widen(int $bytes): void
    {
        $this->sendWindow = Frame::adjustWindow($this->sendWindow, $bytes);
    }

    /** Adds to the send window of every stream; the difference is negative if the server lowered its initial window. */
    public function widenStreams(int $bytes): void
    {
        foreach ($this->streams as $stream) {
            $stream->widen($bytes);
        }
    }

    /** Lets the server send more on this stream. */
    public function credit(Stream $stream, int $bytes): void
    {
        $this->socket->send(Frame::WINDOW_UPDATE, 0, $stream->id, pack('N', $bytes));
    }

    /**
     * Aborts the stream. The server hears nothing of one that was still waiting.
     */
    public function reset(Stream $stream): void
    {
        $wasWaiting = array_key_exists($stream->id, $this->waiting);
        $this->forget($stream);
        if (!$wasWaiting) {
            $this->socket->send(Frame::RST_STREAM, 0, $stream->id, pack('N', Frame::CANCEL));
        }
    }

    /**
     * @param Throwable|null $failure null when the server ended the stream with OK
     */
    public function finish(Stream $stream, ?Throwable $failure): void
    {
        $this->forget($stream);
        $stream->end($failure);
    }

    /**
     * Fails the streams that the server did not take before it began to shut down.
     *
     * @param int $last ID of the last stream it took
     */
    public function refuseAfter(int $last): void
    {
        foreach ($this->streams as $stream) {
            if ($stream->id <= $last && !array_key_exists($stream->id, $this->waiting)) {
                continue;
            }
            $this->finish($stream, new ConnectionFailed('The sidecar is shutting down and did not accept the call'));
        }
    }

    /**
     * Ends every stream because the connection is gone.
     */
    public function endAll(Throwable $reason): void
    {
        $this->waiting = [];
        [$streams, $this->streams] = [$this->streams, []];
        foreach ($streams as $stream) {
            $stream->end($reason);
        }
    }

    /** Seconds until the next deadline of a stream; negative once it has passed. */
    public function timeLeft(): float
    {
        $deadlines = array_map(static fn(Stream $stream): float => $stream->deadline ?? INF, $this->streams);

        return min([INF, ...$deadlines]) - self::now();
    }

    /**
     * Gives up the streams whose deadline has passed.
     */
    public function expire(): void
    {
        $now = self::now();
        foreach ($this->streams as $stream) {
            if (!$stream->isLate($now)) {
                continue;
            }
            $this->reset($stream);
            $stream->end(new SidecarUnavailable('The sidecar did not answer the gRPC call in time'));
        }
    }

    private function forget(Stream $stream): void
    {
        unset($this->streams[$stream->id], $this->waiting[$stream->id]);
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
