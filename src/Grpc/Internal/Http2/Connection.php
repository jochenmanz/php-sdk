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
use Dapr\Grpc\Internal\InsufficientStreamCapacity;
use Dapr\Grpc\Internal\MalformedMessage;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Throwable;

/**
 * HTTP/2 connection for gRPC (RFC 9113) over a PHP stream socket. Shared across all sidecar calls and polled by the
 * scheduler so waiting tasks yield to siblings.
 *
 * Built on stream sockets rather than cURL because libcurl does not signal when a server closes its half of a
 * bidirectional stream unless it also sends RST_STREAM, which would hang the call.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect — one branch per HTTP/2 frame type
// @mago-expect lint:too-many-methods,too-many-properties — one method per frame type alongside HTTP/2 connection state
final class Connection implements Ticker
{
    /** Maximum HTTP/2 stream ID; open a new connection once exhausted. */
    private const int LAST_STREAM = 0x7FFF_FFFF;

    private const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    /** Initial HTTP/2 flow-control window and default max frame size. */
    private const int DEFAULT_WINDOW = 65_535;
    private const int DEFAULT_FRAME = 16_384;

    private const int LARGEST_HEADERS = 1 << 18;

    /** Advertised receive windows (per stream and connection-wide). */
    private const int STREAM_WINDOW = 1 << 20;
    private const int CONNECTION_WINDOW = 1 << 24;

    /** Poll wait (seconds) when idle vs. when other tasks are in flight. */
    private const float IDLE_WAIT = 0.02;
    private const float BUSY_WAIT = 0.001;

    /** @var resource|null null once closed or lost */
    private $socket;

    /** @var array<int, Stream> active streams keyed by stream ID */
    private array $streams = [];

    /** @var array<int, string> HEADERS waiting for a peer stream slot, in creation order */
    private array $waiting = [];

    private int $maxStreams = PHP_INT_MAX;
    private int $requiredStreams = 0;
    private int $nextId = 1;

    private ConnectionPhase $phase = ConnectionPhase::Open;

    private readonly EndSignal $end;

    private bool $greeted = false;

    private string $incoming = '';

    private string $outgoing = '';

    private int $sendWindow = self::DEFAULT_WINDOW;

    private int $streamSendWindow = self::DEFAULT_WINDOW;

    private int $largestFrame = self::DEFAULT_FRAME;

    /** Write failed; no further bytes can be sent, though buffered data may remain to read. */
    private bool $isBroken = false;

    /** Received bytes not yet returned to the connection flow-control window. */
    private int $uncredited = 0;

    private readonly HeaderDecoder $headers;

    /** In-progress header block awaiting CONTINUATION frames. */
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
        $this->end = new EndSignal($this->drive(...));
        $this->headers = new HeaderDecoder();
        $this->outgoing = self::PREFACE;
        // Disable dynamic header table and server push; raise initial stream window.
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
                // Flush small frames immediately instead of waiting for Nagle/delayed ACK.
                'tcp_nodelay' => true,
                // Detect silently dropped peers even while PHP is busy.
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

        if ($socket === false) {
            throw new ConnectionFailed("The sidecar's gRPC port could not be reached: {$reason}");
        }
        if ($endpoint->tls && (stream_get_meta_data($socket)['crypto']['alpn_protocol'] ?? null) !== 'h2') {
            fclose($socket);
            throw new ConnectionFailed('The gRPC endpoint did not negotiate HTTP/2 over TLS');
        }

        return new self($socket, $endpoint);
    }

    /**
     * @param array<string, string> $headers request headers keyed by lowercased name
     * @param float|null $timeout total call timeout in seconds
     *
     * @throws ConnectionFailed when the connection is no longer accepting new calls (nothing was sent)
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
        $this->waiting[$stream->id] = $block;
        $this->admit();

        return $stream;
    }

    /** Enforce the session's requirement now and on every subsequent peer settings change. */
    public function requireConcurrentStreams(int $minimum): void
    {
        $this->requiredStreams = $minimum;
        $this->checkCapacity();
    }

    private function checkCapacity(): void
    {
        if ($this->maxStreams < $this->requiredStreams) {
            throw new InsufficientStreamCapacity(
                "This session needs {$this->requiredStreams} concurrent HTTP/2 streams, the peer permits {$this->maxStreams}",
            );
        }
    }

    private function admit(): void
    {
        while ($this->waiting !== [] && (count($this->streams) - count($this->waiting)) < $this->maxStreams) {
            $id = array_key_first($this->waiting);
            $stream = $this->streams[$id];
            if ($stream->isLate(self::now())) {
                $this->expire();
                continue;
            }
            $block = $this->waiting[$id];
            unset($this->waiting[$id]);
            $this->write(Frame::HEADERS, Frame::END_HEADERS, $id, $block);
            $this->push($stream);
        }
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
        // Poll even with no active streams so server PING and GOAWAY frames are processed.
        $scheduler = Scheduler::get();
        $this->poll(match (true) {
            $scheduler->isHosted() => 0.0,
            $scheduler->inFlight() > count($this->streams) => self::BUSY_WAIT,
            default => self::IDLE_WAIT,
        });
    }

    /**
     * Returns whether new streams may be opened. Draining connections finish in-flight calls but reject new ones.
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
     * Fulfilled when the connection begins draining gracefully; rejected if the connection is lost.
     *
     * @return PromiseInterface<null, mixed>
     */
    public function closing(): PromiseInterface
    {
        return $this->end->promise();
    }

    /**
     * @param Throwable|null $failure null for a graceful drain
     */
    private function leave(?Throwable $failure): void
    {
        if ($this->phase !== ConnectionPhase::Open) {
            return;
        }
        $this->phase = $failure === null ? ConnectionPhase::Draining : ConnectionPhase::Lost;
        $this->end->give($failure);
    }

    public function close(): void
    {
        $this->lose(new SidecarUnavailable('The gRPC connection was closed'));
    }

    /**
     * Synchronously polls until `$promise` settles (for callers outside a task).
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
        // Signals interrupt stream_select() with a warning, which is not a failure.
        $ready = self::quietly(static function () use (&$readable, &$writable, &$except, $wait): int|false {
            return stream_select($readable, $writable, $except, 0, $wait);
        });
        $isReady = $ready !== false && $ready > 0;
        // Read first even after write failure so any trailing GOAWAY reason is captured.
        if ($this->isBroken || $isReady && $readable !== []) {
            $this->read();
        }
        if ($isReady && $writable !== []) {
            $this->flush();
        }
        $this->expire();
        $this->admit();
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
        } catch (MalformedMessage|InsufficientStreamCapacity $failure) {
            $this->lose($failure);

            return;
        }
        if ($closed || $this->isBroken) {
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
        if (array_key_exists($frame->stream, $this->waiting)) {
            throw new MalformedMessage('Frame for an unopened stream');
        }
        $stream = $this->streams[$frame->stream] ?? null;
        // No other frame type may interleave an incomplete header block.
        $continues = $frame->type === Frame::CONTINUATION ? $frame->stream : null;
        if ($continues !== $this->block?->stream) {
            throw new MalformedMessage('Unexpected frame interleaved in header block');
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
            default => null, // ignore unknown frame types per RFC 9113
        };
    }

    private function onData(Frame $frame, ?Stream $stream): void
    {
        $size = strlen($frame->payload);
        // Credit the connection window immediately so one unread stream cannot stall the connection.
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
            throw new MalformedMessage('Unexpected CONTINUATION frame with no open header block');
        }
        if (strlen($block->bytes) > self::LARGEST_HEADERS) {
            throw new MalformedMessage('Header block exceeds maximum size');
        }
        if (!$frame->has(Frame::END_HEADERS)) {
            $this->block = $block;

            return;
        }
        $this->block = null;
        // Decode even for closed streams so the HPACK dynamic table stays synchronized.
        $headers = $this->headers->decode($block->bytes);
        $stream = $this->streams[$block->stream] ?? null;
        if ($stream === null || !$block->endsStream() && !self::isForeign($headers)) {
            return;
        }
        if (!$block->endsStream()) {
            // An intermediary sent a non-gRPC response; reset so its body is not parsed as protobuf.
            $this->reset($stream);
        }
        $this->finish($stream, self::failureOf($headers));
    }

    /**
     * Returns whether response headers indicate a non-gRPC response. Interim 1xx headers are ignored.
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
     * Maps trailing headers to a `GrpcException`, or `null` for `GrpcStatus::OK`.
     *
     * @param array<string, string> $headers
     */
    private static function failureOf(array $headers): ?GrpcException
    {
        $code = $headers['grpc-status'] ?? null;
        if ($code === null) {
            $http = $headers[':status'] ?? 'unknown';

            return new GrpcException(self::statusOf($http), "Non-gRPC response (HTTP status {$http})");
        }
        $status = preg_match('/^[0-9]+$/D', $code) === 1 ? GrpcStatus::tryFrom((int) $code) : null;

        return $status === GrpcStatus::OK
            ? null
            : new GrpcException($status ?? GrpcStatus::UNKNOWN, rawurldecode($headers['grpc-message'] ?? ''));
    }

    /**
     * Maps HTTP statuses from intermediaries to gRPC status codes per the gRPC-over-HTTP2 spec.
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
        if (
            $frame->stream !== 0
            || (strlen($frame->payload) % 6) !== 0
            || $frame->has(Frame::ACK) && $frame->payload !== ''
        ) {
            throw new MalformedMessage('Invalid SETTINGS frame');
        }
        if ($frame->has(Frame::ACK)) {
            return;
        }
        foreach (str_split($frame->payload, 6) as $setting) {
            /** @var array{id: int, value: int} $entry */
            $entry = unpack('nid/Nvalue', $setting);
            if ($entry['id'] === 3) {
                $this->maxStreams = $entry['value'];
            }
            if ($entry['id'] === 4) {
                if ($entry['value'] > 0x7FFF_FFFF) {
                    throw new MalformedMessage('Invalid initial window size');
                }
                foreach ($this->streams as $stream) {
                    $stream->widen($entry['value'] - $this->streamSendWindow);
                }
                $this->streamSendWindow = $entry['value'];
            }
            if ($entry['id'] === 5) {
                if ($entry['value'] < self::DEFAULT_FRAME || $entry['value'] > 0xFF_FFFF) {
                    throw new MalformedMessage('Invalid maximum frame size');
                }
                $this->largestFrame = $entry['value'];
            }
        }
        $this->checkCapacity();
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
        /** @var array{last: int, error: int} $goAway */
        $goAway = unpack('Nlast/Nerror', $frame->payload);
        $last = $goAway['last'] & self::LAST_STREAM;
        $refused = array_filter(
            $this->streams,
            fn(Stream $stream): bool => $stream->id > $last || array_key_exists($stream->id, $this->waiting),
        );
        foreach ($refused as $stream) {
            $this->finish($stream, new ConnectionFailed('The sidecar is shutting down and did not accept the call'));
        }
        if ($goAway['error'] !== 0) {
            $this->lose(
                new SidecarUnavailable("The sidecar ended the gRPC connection (HTTP/2 error {$goAway['error']})"),
            );

            return;
        }
        $this->leave(null);
    }

    private function onWindowUpdate(Frame $frame, ?Stream $stream): void
    {
        $bytes = $frame->number() & 0x7FFF_FFFF;
        if (strlen($frame->payload) !== 4 || $bytes === 0) {
            throw new MalformedMessage('Invalid WINDOW_UPDATE');
        }
        if ($frame->stream === 0) {
            $this->sendWindow = Frame::adjustWindow($this->sendWindow, $bytes);
        }
        $stream?->widen($bytes);
        $this->pushAll();
    }

    private function finish(?Stream $stream, ?Throwable $failure): void
    {
        if ($stream !== null) {
            unset($this->streams[$stream->id], $this->waiting[$stream->id]);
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
        if (array_key_exists($stream->id, $this->waiting)) {
            return;
        }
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
        if (array_key_exists($stream->id, $this->waiting)) {
            unset($this->waiting[$stream->id]);
            return;
        }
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
                $this->isBroken = true; // next poll drains remaining reads and closes
                $this->outgoing = '';

                return;
            }
            if ($written === 0) {
                return; // socket buffer full; retry on next poll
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
        $this->waiting = [];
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
