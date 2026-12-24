<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Concurrency\Internal\NetworkTicker;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\Endpoint;
use Dapr\Grpc\Internal\InsufficientStreamCapacity;
use Dapr\Grpc\Internal\MalformedMessage;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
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
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods — one method per frame about the connection beside the calls
final class Connection implements NetworkTicker
{
    /** Receive windows granted to the server: for the whole connection and for each stream. */
    public const int WINDOW = 1 << 24;
    public const int STREAM_WINDOW = 1 << 20;

    private readonly FrameSocket $socket;

    private readonly PeerSettings $peer;

    private readonly Multiplexer $streams;

    private readonly ResponseReader $responses;

    private ConnectionPhase $phase = ConnectionPhase::Open;

    private readonly EndSignal $end;

    /**
     * @param resource $socket a connected socket
     * @param \Closure(): void|null $onClose
     */
    public function __construct(
        $socket,
        private readonly Endpoint $endpoint,
        ?\Closure $onClose = null,
    ) {
        $this->socket = new FrameSocket($socket, $endpoint->authority(), $onClose);
        $this->peer = new PeerSettings();
        $this->streams = new Multiplexer($this->socket, $this->peer, $this->drive(...));
        $this->responses = new ResponseReader($this->socket, $this->streams);
        $this->end = new EndSignal($this->drive(...));
        // Disable dynamic header table and server push; raise initial stream window.
        $this->socket->send(Frame::SETTINGS, 0, 0, pack('nNnNnN', 1, 0, 2, 0, 4, self::STREAM_WINDOW));
        $this->socket->send(Frame::WINDOW_UPDATE, 0, 0, pack('N', self::WINDOW - Frame::DEFAULT_WINDOW));
        Scheduler::get()->attach($this);
    }

    /**
     * @throws ConnectionFailed when the sidecar cannot be reached
     */
    public static function open(Endpoint $endpoint, float $timeout): self
    {
        return new self(new Dialer($endpoint, $timeout)->dial(), $endpoint);
    }

    /**
     * Same as {@see open()}, for a process that may block for longer than the sidecar waits for the answer to a ping.
     *
     * @throws ConnectionFailed when the sidecar cannot be reached
     */
    public static function openRelayed(
        Endpoint $endpoint,
        float $timeout,
        LoggerInterface $logger = new NullLogger(),
    ): self {
        $relay = RelayProcess::start($endpoint, $timeout);
        if ($relay !== null) {
            return new self($relay->socket, $endpoint, $relay->stop(...));
        }
        $logger->warning(
            'The worker could not start its second PHP process, relay-to-sidecar.php. Is proc_open() switched off? If your code '
            . 'blocks for more than about ten seconds, Dapr closes the connection and delivers the same work again.',
        );

        return self::open($endpoint, $timeout);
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
        $stream = $this->streams->open($this->requestHeaders($path, $headers, $timeout), $timeout);
        if ($this->streams->isExhausted()) {
            $this->leave(null);
        }

        return $stream;
    }

    /**
     * @param array<string, string> $headers
     */
    private function requestHeaders(string $path, array $headers, ?float $timeout): string
    {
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

        return implode('', array_map(HeaderDecoder::encode(...), array_keys($all), $all));
    }

    /** Enforce the session's requirement now and on every subsequent peer settings change. */
    public function requireConcurrentStreams(int $minimum): void
    {
        $this->peer->requireStreams($minimum);
    }

    #[\Override]
    public function inFlight(): int
    {
        return $this->streams->count();
    }

    #[\Override]
    public function tick(): void
    {
        // Poll even with no active streams so server PING and GOAWAY frames are processed.
        $this->poll(0.0);
    }

    #[\Override]
    public function wait(float $seconds): void
    {
        $this->poll($seconds);
    }

    /**
     * Returns whether new streams may be opened. Draining connections finish in-flight calls but reject new ones.
     */
    public function acceptsCalls(): bool
    {
        return $this->phase === ConnectionPhase::Open;
    }

    /**
     * Whether the sidecar has served any call on this connection. One that it only ended does not count.
     */
    public function hasAnswered(): bool
    {
        return $this->responses->hasAnswered;
    }

    /**
     * Whether the sidecar has announced the end of the connection, which may have come since.
     */
    public function hasDrained(): bool
    {
        return $this->phase === ConnectionPhase::Draining || $this->phase === ConnectionPhase::Drained;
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
        $this->phase = match ($this->phase) {
            ConnectionPhase::Open => $failure === null ? ConnectionPhase::Draining : ConnectionPhase::Lost,
            ConnectionPhase::Draining => $failure === null ? ConnectionPhase::Draining : ConnectionPhase::Drained,
            ConnectionPhase::Drained, ConnectionPhase::Lost => $this->phase,
        };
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
        // At most until the next deadline. A response that arrived in time while PHP was busy still counts.
        [$canReceive, $canFlush] = $this->socket->wait(max(0.0, min($seconds, $this->streams->timeLeft())));
        if ($canReceive) {
            $this->receive();
        }
        if ($canFlush) {
            $this->socket->flush();
        }
        $this->streams->expire();
        $this->streams->admit();
    }

    private function receive(): void
    {
        $this->socket->receive();
        try {
            foreach ($this->socket->frames() as $frame) {
                $this->handle($frame);
            }
            if ($this->socket->isIgnored()) {
                throw new MalformedMessage('The sidecar does not read the answers to its frames');
            }
        } catch (MalformedMessage|InsufficientStreamCapacity $failure) {
            $this->lose($failure);

            return;
        }
        if ($this->socket->hasEnded()) {
            $this->lose(new SidecarUnavailable('The sidecar closed the gRPC connection'));
        }
    }

    /**
     * @throws MalformedMessage
     */
    private function handle(Frame $frame): void
    {
        $stream = $this->streams->find($frame->stream);
        $this->responses->checkOrder($frame);
        match ($frame->type) {
            Frame::DATA => $this->responses->onData($frame, $stream),
            Frame::HEADERS, Frame::CONTINUATION => $this->responses->onHeaders($frame, $stream),
            Frame::RST_STREAM => $this->responses->onReset($frame, $stream),
            Frame::SETTINGS => $this->onSettings($frame),
            Frame::PING => $this->onPing($frame),
            Frame::GOAWAY => $this->onGoAway($frame),
            Frame::WINDOW_UPDATE => $this->onWindowUpdate($frame, $stream),
            default => null, // ignore unknown frame types per RFC 9113
        };
    }

    private function onPing(Frame $frame): void
    {
        if (!$frame->has(Frame::ACK)) {
            $this->socket->send(Frame::PING, Frame::ACK, 0, $frame->payload);
        }
    }

    /**
     * @throws MalformedMessage
     * @throws InsufficientStreamCapacity
     */
    private function onSettings(Frame $frame): void
    {
        $settings = PeerSettings::read($frame);
        if ($frame->has(Frame::ACK)) {
            return;
        }
        foreach ($settings as [$id, $value]) {
            $before = $this->peer->streamWindow;
            $this->peer->apply($id, $value);
            if ($this->peer->streamWindow !== $before) {
                $this->streams->widenStreams($this->peer->streamWindow - $before);
            }
        }
        $this->peer->checkCapacity();
        $this->socket->send(Frame::SETTINGS, Frame::ACK, 0, '');
        $this->streams->pushAll();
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
        $this->streams->refuseAfter($goAway['last'] & Frame::LARGEST_NUMBER);
        if ($goAway['error'] !== 0) {
            $this->lose(
                new SidecarUnavailable("The sidecar ended the gRPC connection (HTTP/2 error {$goAway['error']})"),
            );

            return;
        }
        $this->leave(null);
    }

    /**
     * @throws MalformedMessage
     */
    private function onWindowUpdate(Frame $frame, ?Stream $stream): void
    {
        $bytes = $frame->number() & Frame::LARGEST_NUMBER;
        if (strlen($frame->payload) !== 4 || $bytes === 0) {
            throw new MalformedMessage('Invalid WINDOW_UPDATE');
        }
        if ($frame->stream === 0) {
            $this->streams->widen($bytes);
        }
        $stream?->widen($bytes);
        $this->streams->pushAll();
    }

    private function lose(Throwable $reason): void
    {
        $this->leave($reason);
        $this->socket->close();
        $this->streams->endAll($reason);
    }
}
