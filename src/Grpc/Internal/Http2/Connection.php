<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Concurrency\Internal\Ticker;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\GrpcException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\GrpcStatus;
use Dapr\Grpc\Internal\Endpoint;
use Dapr\Grpc\Internal\MalformedMessage;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Throwable;

/**
 * An HTTP/2 connection for gRPC (RFC 9113) on a PHP stream socket. All calls to the sidecar share it, and the scheduler
 * polls it, so a task that waits for a message lets the others run.
 *
 * It is not built on cURL, because libcurl does not report that a server ended a two-way call while our side is still
 * open, unless the server also resets the stream: such a call would hang.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect — one small branch per frame type of the protocol
// @mago-expect lint:too-many-methods,too-many-properties — one method per frame type, and the state HTTP/2 defines
final class Connection implements Ticker
{
    /** HTTP/2 numbers the calls of a connection up to here; then it takes a new connection. */
    private const int LAST_STREAM = 0x7FFF_FFFF;

    private const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    /** The window HTTP/2 starts with, and the largest frame either side may send by default. */
    private const int DEFAULT_WINDOW = 65_535;
    private const int DEFAULT_FRAME = 16_384;

    private const int LARGEST_HEADERS = 1 << 18;

    /** How much the sidecar may send ahead, per call and in all. */
    private const int STREAM_WINDOW = 1 << 20;
    private const int CONNECTION_WINDOW = 1 << 24;

    /** Seconds one scheduler round may wait here when nothing else is in flight, and when something is. */
    private const float IDLE_WAIT = 0.02;
    private const float BUSY_WAIT = 0.001;

    /** @var resource|null null once the connection is lost */
    private $socket;

    /** @var array<int, Stream> the calls that have not ended, by stream ID */
    private array $streams = [];

    private int $nextId = 1;

    private ConnectionPhase $phase = ConnectionPhase::Open;

    /** Why the connection was lost. */
    private ?Throwable $loss = null;

    /** @var list<Promise> settled when the connection leaves the open phase */
    private array $watchers = [];

    private bool $greeted = false;

    private string $incoming = '';

    private string $outgoing = '';

    private int $sendWindow = self::DEFAULT_WINDOW;

    private int $streamSendWindow = self::DEFAULT_WINDOW;

    private int $largestFrame = self::DEFAULT_FRAME;

    /** Received bytes the server has not been allowed to replace yet. */
    private int $uncredited = 0;

    private readonly HeaderDecoder $headers;

    /** A header block that continues in the next frame. */
    private ?HeaderBlock $block = null;

    /**
     * @param resource $socket a connected socket
     */
    public function __construct(
        $socket,
        private readonly Endpoint $endpoint,
    ) {
        stream_set_blocking($socket, false);
        $this->socket = $socket;
        $this->headers = new HeaderDecoder();
        $this->outgoing = self::PREFACE;
        // No dynamic header table, no server push, and room to send ahead
        $this->write(Frame::SETTINGS, 0, 0, pack('nNnNnN', 1, 0, 2, 0, 4, self::STREAM_WINDOW));
        $this->write(Frame::WINDOW_UPDATE, 0, 0, pack('N', self::CONNECTION_WINDOW - self::DEFAULT_WINDOW));
        Scheduler::get()->attach($this);
    }

    /**
     * @throws ConnectionFailed when the sidecar cannot be reached
     */
    public static function open(Endpoint $endpoint, float $timeout): self
    {
        $context = stream_context_create([
            'socket' => [
                // Small frames go out at once instead of waiting for an acknowledgement
                'tcp_nodelay' => true,
                // The kernel notices a peer that is gone without a goodbye, also while PHP is busy
                'so_keepalive' => true,
                'tcp_keepidle' => 30,
                'tcp_keepintvl' => 10,
                'tcp_keepcnt' => 3,
            ],
            'ssl' => ['alpn_protocols' => 'h2', 'peer_name' => trim($endpoint->host, '[]')],
        ]);
        $address = ($endpoint->tls ? 'tls' : 'tcp') . "://{$endpoint->authority()}";
        $reason = '';
        set_error_handler(static function (int $_, string $message) use (&$reason): bool {
            $reason = $message;

            return true;
        });
        try {
            $socket = stream_socket_client($address, timeout: $timeout, context: $context);
        } finally {
            restore_error_handler();
        }

        return $socket === false
            ? throw new ConnectionFailed("The sidecar's gRPC port could not be reached: {$reason}")
            : new self($socket, $endpoint);
    }

    /**
     * @param array<string, string> $headers sent with the call, by lower-case name
     * @param float|null $timeout seconds the whole call may take
     *
     * @throws ConnectionFailed when the connection takes no new calls; nothing was sent
     */
    public function call(string $path, array $headers, ?float $timeout = null): Stream
    {
        if (!$this->acceptsCalls()) {
            throw new ConnectionFailed('The gRPC connection to the sidecar is closed');
        }
        $stream = new Stream(
            $this->nextId,
            $this->streamSendWindow,
            $timeout === null ? null : self::now() + $timeout,
            $this->credit(...),
            $this->push(...),
            $this->reset(...),
            $this->drive(...),
        );
        $this->nextId += 2;
        $this->streams[$stream->id] = $stream;
        if ($this->nextId > self::LAST_STREAM) {
            $this->leave(null);
        }

        $block = '';
        $all = [
            ':method' => 'POST',
            ':scheme' => $this->endpoint->tls ? 'https' : 'http',
            ':path' => $path,
            ':authority' => $this->endpoint->authority(),
            'content-type' => 'application/grpc',
            'te' => 'trailers',
            'user-agent' => 'DaprPHPSDK/v2.0',
            ...($timeout === null ? [] : ['grpc-timeout' => (int) ceil($timeout * 1000) . 'm']),
            ...$headers,
        ];
        foreach ($all as $name => $value) {
            $block .= HeaderDecoder::encode($name, $value);
        }
        $this->write(Frame::HEADERS, Frame::END_HEADERS, $stream->id, $block);

        return $stream;
    }

    #[\Override]
    public function inFlight(): int
    {
        return count($this->streams);
    }

    #[\Override]
    public function tick(): void
    {
        if ($this->socket === null) {
            return;
        }
        // Also without a call, because the server still sends pings and may close the connection
        $scheduler = Scheduler::get();
        $this->poll(match (true) {
            $scheduler->isHosted() => 0.0,
            $scheduler->inFlight() > count($this->streams) => self::BUSY_WAIT,
            default => self::IDLE_WAIT,
        });
    }

    /**
     * Whether new calls can be made. A sidecar or proxy that is about to close the connection finishes the open calls and
     * takes no more.
     */
    public function acceptsCalls(): bool
    {
        return $this->phase === ConnectionPhase::Open;
    }

    public function isDraining(): bool
    {
        return $this->phase === ConnectionPhase::Draining;
    }

    /**
     * Fulfilled once the connection takes no new calls although nothing went wrong, and rejected when it is lost.
     *
     * @return PromiseInterface<null, mixed>
     */
    public function closing(): PromiseInterface
    {
        $promise = new Promise(function () use (&$promise): void {
            if ($promise instanceof PromiseInterface) {
                $this->drive($promise);
            }
        });
        $this->watchers[] = $promise;
        $this->tellWatchers();

        return $promise;
    }

    /**
     * @param Throwable|null $failure null when the connection closes in good order
     */
    private function leave(?Throwable $failure): void
    {
        if ($this->phase !== ConnectionPhase::Open) {
            return;
        }
        $this->phase = $failure === null ? ConnectionPhase::Draining : ConnectionPhase::Lost;
        $this->loss = $failure;
        $this->tellWatchers();
    }

    private function tellWatchers(): void
    {
        if ($this->phase === ConnectionPhase::Open) {
            return;
        }
        [$watchers, $this->watchers] = [$this->watchers, []];
        foreach ($watchers as $watcher) {
            match (true) {
                $watcher->getState() !== PromiseInterface::PENDING => null, // cancelled, with the task that waited
                $this->loss !== null => $watcher->reject($this->loss),
                default => $watcher->resolve(null),
            };
        }
    }

    public function close(): void
    {
        $this->lose(new SidecarUnavailable('The gRPC connection was closed'));
    }

    /**
     * Blocks until the promise is settled: for a caller outside a task.
     */
    private function drive(PromiseInterface $promise): void
    {
        while ($promise->getState() === PromiseInterface::PENDING) {
            $this->poll(0.25);
            Utils::queue()->run();
        }
    }

    private function poll(float $seconds): void
    {
        if ($this->socket === null) {
            $this->lose(new SidecarUnavailable('The gRPC connection was lost'));

            return;
        }
        $readable = [$this->socket];
        $writable = $this->outgoing === '' ? [] : [$this->socket];
        $except = [];
        $wait = (int) ($seconds * 1_000_000);
        // A signal interrupts the wait with a warning, which is no failure
        $ready = self::quietly(static function () use (&$readable, &$writable, &$except, $wait): int|false {
            return stream_select($readable, $writable, $except, 0, $wait);
        });
        if ($ready !== false && $ready > 0) {
            if ($writable !== []) {
                $this->flush();
            }
            if ($readable !== []) {
                $this->read();
            }
        }
        $this->expire();
    }

    private function read(): void
    {
        $closed = false;
        do {
            $socket = $this->socket;
            $bytes = $socket === null ? '' : self::quietly(static fn(): string|false => fread($socket, 262_144));
            $this->incoming .= (string) $bytes;
            $closed = $bytes === false || $socket !== null && feof($socket);
        } while ($bytes !== '' && $bytes !== false && !$closed);

        try {
            $this->parse();
        } catch (MalformedMessage $malformed) {
            $this->lose($malformed);

            return;
        }
        if ($closed) {
            $this->lose(new SidecarUnavailable('The sidecar closed the gRPC connection'));
        }
    }

    /**
     * @throws MalformedMessage
     */
    private function parse(): void
    {
        $offset = 0;
        while (($frame = Frame::read($this->incoming, $offset)) !== null) {
            if (!$this->greeted && $frame->type !== Frame::SETTINGS || strlen($frame->payload) > self::DEFAULT_FRAME) {
                throw new MalformedMessage(
                    "{$this->endpoint->authority()} does not speak gRPC. Is it the sidecar's gRPC port (DAPR_GRPC_PORT)?",
                );
            }
            $this->greeted = true;
            $this->handle($frame);
        }
        $this->incoming = substr($this->incoming, $offset);
    }

    /**
     * @throws MalformedMessage
     */
    private function handle(Frame $frame): void
    {
        $stream = $this->streams[$frame->stream] ?? null;
        // Nothing may come between the frames of a header block
        $continues = $frame->type === Frame::CONTINUATION ? $frame->stream : null;
        if ($continues !== $this->block?->stream) {
            throw new MalformedMessage('The sidecar sent a header block in the wrong order');
        }
        match ($frame->type) {
            Frame::DATA => $this->onData($frame, $stream),
            Frame::HEADERS => $this->onHeaders(
                new HeaderBlock($frame->stream, $frame->content(), $frame->flags),
                $frame,
            ),
            Frame::CONTINUATION => $this->onHeaders($this->block?->with($frame->payload), $frame),
            Frame::RST_STREAM => $this->finish(
                $stream,
                new GrpcException(
                    GrpcStatus::UNAVAILABLE,
                    "The sidecar reset the call (HTTP/2 error {$frame->number()})",
                ),
            ),
            Frame::SETTINGS => $this->onSettings($frame),
            Frame::PING => $frame->has(Frame::ACK) ? null : $this->write(Frame::PING, Frame::ACK, 0, $frame->payload),
            Frame::GOAWAY => $this->onGoAway($frame),
            Frame::WINDOW_UPDATE => $this->onWindowUpdate($frame, $stream),
            default => null, // unknown frames are ignored, as HTTP/2 asks for
        };
    }

    private function onData(Frame $frame, ?Stream $stream): void
    {
        $size = strlen($frame->payload);
        // One call that nobody reads must not stop the others, so the connection's window opens at once
        $this->uncredited += $size;
        if ($this->uncredited > (self::CONNECTION_WINDOW / 4)) {
            $this->write(Frame::WINDOW_UPDATE, 0, 0, pack('N', $this->uncredited));
            $this->uncredited = 0;
        }
        $stream?->receive($frame->content(), $size);
        if ($frame->has(Frame::END_STREAM)) {
            $this->finish(
                $stream,
                new GrpcException(GrpcStatus::INTERNAL, 'The sidecar ended the call without a status'),
            );
        }
    }

    /**
     * @throws MalformedMessage
     */
    private function onHeaders(?HeaderBlock $block, Frame $frame): void
    {
        if ($block === null) {
            throw new MalformedMessage('A header block continues that never began');
        }
        if (strlen($block->bytes) > self::LARGEST_HEADERS) {
            throw new MalformedMessage('The sidecar sent too many headers');
        }
        if (!$frame->has(Frame::END_HEADERS)) {
            $this->block = $block;

            return;
        }
        $this->block = null;
        // Decoded even for a call that is over, because the blocks build on each other
        $headers = $this->headers->decode($block->bytes);
        $stream = $this->streams[$block->stream] ?? null;
        if ($stream === null || !$block->endsStream() && !self::isForeign($headers)) {
            return;
        }
        if (!$block->endsStream()) {
            // A proxy answers itself; its page must not be read as messages
            $this->reset($stream);
        }
        $this->finish($stream, self::failureOf($headers));
    }

    /**
     * Whether an answer begins that is no gRPC. Interim answers (1xx) say nothing yet.
     *
     * @param array<string, string> $headers
     */
    private static function isForeign(array $headers): bool
    {
        $http = $headers[':status'] ?? '';

        return match (true) {
            $http === '', str_starts_with($http, '1') => false,
            $http === '200' => !str_starts_with($headers['content-type'] ?? 'application/grpc', 'application/grpc'),
            default => true,
        };
    }

    /**
     * The failure that the last headers of a call report, or null when it succeeded.
     *
     * @param array<string, string> $headers
     */
    private static function failureOf(array $headers): ?GrpcException
    {
        $code = $headers['grpc-status'] ?? null;
        if ($code === null) {
            $http = $headers[':status'] ?? 'unknown';

            return new GrpcException(self::statusOf($http), "The answer is no gRPC (HTTP status {$http})");
        }
        $status = ctype_digit($code) ? GrpcStatus::tryFrom((int) $code) : null;

        return $status === GrpcStatus::OK
            ? null
            : new GrpcException($status ?? GrpcStatus::UNKNOWN, rawurldecode($headers['grpc-message'] ?? ''));
    }

    /**
     * What an HTTP status means for a call, as gRPC defines it for proxies that answer themselves.
     */
    private static function statusOf(string $http): GrpcStatus
    {
        return match ($http) {
            '400' => GrpcStatus::INTERNAL,
            '401' => GrpcStatus::UNAUTHENTICATED,
            '403' => GrpcStatus::PERMISSION_DENIED,
            '404' => GrpcStatus::UNIMPLEMENTED,
            '429', '502', '503', '504' => GrpcStatus::UNAVAILABLE,
            default => GrpcStatus::UNKNOWN,
        };
    }

    private function onSettings(Frame $frame): void
    {
        if ($frame->has(Frame::ACK)) {
            return;
        }
        foreach (str_split($frame->payload, 6) as $setting) {
            if (strlen($setting) !== 6) {
                continue;
            }
            /** @var array{id: int, value: int} $entry */
            $entry = unpack('nid/Nvalue', $setting);
            if ($entry['id'] === 4) {
                foreach ($this->streams as $stream) {
                    $stream->widen($entry['value'] - $this->streamSendWindow);
                }
                $this->streamSendWindow = $entry['value'];
            }
            if ($entry['id'] === 5) {
                $this->largestFrame = $entry['value'];
            }
        }
        $this->write(Frame::SETTINGS, Frame::ACK, 0, '');
        $this->pushAll();
    }

    /**
     * @throws MalformedMessage
     */
    private function onGoAway(Frame $frame): void
    {
        if (strlen($frame->payload) < 8) {
            throw new MalformedMessage('The sidecar closed the connection with an incomplete frame');
        }
        /** @var array{last: int, error: int} $goodbye */
        $goodbye = unpack('Nlast/Nerror', $frame->payload);
        $last = $goodbye['last'] & self::LAST_STREAM;
        $refused = array_filter($this->streams, static fn(Stream $stream): bool => $stream->id > $last);
        foreach ($refused as $stream) {
            $this->finish($stream, new ConnectionFailed('The sidecar is shutting down and did not take the call'));
        }
        if ($goodbye['error'] !== 0) {
            $this->lose(
                new SidecarUnavailable("The sidecar ended the gRPC connection (HTTP/2 error {$goodbye['error']})"),
            );

            return;
        }
        $this->leave(null);
    }

    private function onWindowUpdate(Frame $frame, ?Stream $stream): void
    {
        if ($frame->stream === 0) {
            $this->sendWindow += $frame->number();
        }
        $stream?->widen($frame->number());
        $this->pushAll();
    }

    private function finish(?Stream $stream, ?Throwable $failure): void
    {
        if ($stream !== null) {
            unset($this->streams[$stream->id]);
            $stream->end($failure);
        }
    }

    private function expire(): void
    {
        $now = self::now();
        foreach (array_filter($this->streams, static fn(Stream $stream): bool => $stream->isLate($now)) as $stream) {
            $this->reset($stream);
            $stream->end(new GrpcException(GrpcStatus::DEADLINE_EXCEEDED, 'The sidecar did not answer in time'));
        }
    }

    private function pushAll(): void
    {
        foreach ($this->streams as $stream) {
            $this->push($stream);
        }
    }

    private function push(Stream $stream): void
    {
        while (($chunk = $stream->take(min($this->sendWindow, $this->largestFrame))) !== null) {
            [$bytes, $last] = $chunk;
            $this->sendWindow -= strlen($bytes);
            $this->write(Frame::DATA, $last ? Frame::END_STREAM : 0, $stream->id, $bytes);
        }
    }

    private function credit(Stream $stream, int $bytes): void
    {
        $this->write(Frame::WINDOW_UPDATE, 0, $stream->id, pack('N', $bytes));
    }

    private function reset(Stream $stream): void
    {
        unset($this->streams[$stream->id]);
        $this->write(Frame::RST_STREAM, 0, $stream->id, pack('N', Frame::CANCEL));
    }

    private function write(int $type, int $flags, int $stream, string $payload): void
    {
        $this->outgoing .= Frame::encode($type, $flags, $stream, $payload);
        $this->flush();
    }

    private function flush(): void
    {
        while ($this->socket !== null && $this->outgoing !== '') {
            $socket = $this->socket;
            $bytes = $this->outgoing;
            $written = self::quietly(static fn(): int|false => fwrite($socket, $bytes));
            if ($written === false) {
                $this->lose(new SidecarUnavailable('The gRPC connection to the sidecar broke'));

                return;
            }
            if ($written === 0) {
                return; // the socket is full; the next poll goes on
            }
            $this->outgoing = substr($this->outgoing, $written);
        }
    }

    private function lose(Throwable $reason): void
    {
        $this->leave($reason);
        if ($this->socket !== null) {
            fclose($this->socket);
            $this->socket = null;
        }
        [$streams, $this->streams] = [$this->streams, []];
        foreach ($streams as $stream) {
            $stream->end($reason);
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private static function quietly(\Closure $call): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
