<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Closure;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Grpc\Internal\Endpoint;
use Dapr\Grpc\Internal\Http2\Connection;
use Dapr\Grpc\Internal\Http2\Frame;
use Dapr\Grpc\Internal\Http2\HeaderDecoder;

/**
 * In-process server side of a gRPC connection over a socket pair, driven by the scheduler so code under test runs
 * in a task. Records received frames and lets tests reply frame by frame.
 */
final class GrpcServer implements Ticker
{
    private const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    public readonly Connection $client;

    /** @var list<Frame> all frames except DATA and call HEADERS */
    public array $control = [];

    /** @var array<int, array<string, string>> request headers by stream */
    public array $headers = [];

    /** @var array<int, list<string>> received messages by stream */
    public array $messages = [];

    /** @var array<int, true> streams whose client side is closed */
    public array $finished = [];

    /** @var resource */
    private $socket;

    private string $incoming = '';

    private bool $greeted = false;

    /** @var array<int, string> */
    private array $partial = [];

    /**
     * @param Closure(self, int, string, string): void|null $onMessage called with the stream, its path and a message
     * @param Closure(self, int): void|null $onFinish called when the client half-closes a stream
     * @param resource|null $accepted a real connection to serve instead of `$client`
     */
    public function __construct(
        private readonly ?Closure $onMessage = null,
        private readonly ?Closure $onFinish = null,
        mixed $accepted = null,
    ) {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: throw new \RuntimeException();
        $this->socket = $accepted ?? $server;
        stream_set_blocking($this->socket, false);
        $this->client = new Connection($client, new Endpoint('sidecar', 50001));
        Scheduler::get()->attach($this);
        $this->write(Frame::SETTINGS, 0, 0, '');
    }

    #[\Override]
    public function tick(): void
    {
        if (!is_resource($this->socket)) {
            return;
        }
        $this->incoming .= (string) fread($this->socket, 1 << 20);
        if (!$this->greeted) {
            if (!str_starts_with($this->incoming, self::PREFACE)) {
                return;
            }
            $this->incoming = substr($this->incoming, strlen(self::PREFACE));
            $this->greeted = true;
        }
        $offset = 0;
        while (($frame = Frame::read($this->incoming, $offset)) !== null) {
            $this->receive($frame);
        }
        $this->incoming = substr($this->incoming, $offset);
    }

    #[\Override]
    public function inFlight(): int
    {
        return 0;
    }

    public function write(int $type, int $flags, int $stream, string $payload): void
    {
        $this->raw(Frame::encode($type, $flags, $stream, $payload));
    }

    public function raw(string $bytes): void
    {
        while ($bytes !== '') {
            $sent = @fwrite($this->socket, $bytes);
            if ($sent === false) {
                return; // the other side is gone
            }
            $bytes = substr($bytes, $sent);
            $this->client->tick();
            if ($sent === 0) {
                // A client in another process reads when it gets to it
                [$none, $writable] = [null, [$this->socket]];
                stream_select($none, $writable, $none, 0, 1_000);
            }
        }
    }

    public function respond(int $stream, string ...$messages): void
    {
        $this->write(Frame::HEADERS, Frame::END_HEADERS, $stream, self::block([
            ':status' => '200',
            'content-type' => 'application/grpc',
        ]));
        foreach ($messages as $message) {
            $this->message($stream, $message);
        }
    }

    public function message(int $stream, string $message): void
    {
        foreach (str_split("\x00" . pack('N', strlen($message)) . $message, 16_384) as $chunk) {
            $this->write(Frame::DATA, 0, $stream, $chunk);
        }
    }

    public function end(int $stream, int $status = 0, string $message = ''): void
    {
        $this->write(Frame::HEADERS, Frame::END_HEADERS | Frame::END_STREAM, $stream, self::block([
            'grpc-status' => (string) $status,
            'grpc-message' => rawurlencode($message),
        ]));
    }

    /**
     * A sidecar that shuts down after it has taken the first call, and answers nothing.
     */
    public static function drainingSilently(): self
    {
        return new self(static fn(self $server, int $stream) => $server->write(Frame::GOAWAY, 0, 0, pack('NN', $stream, 0)));
    }

    /**
     * @param string $lastBytes trailing bytes sent right before closing the connection
     */
    public function close(string $lastBytes = ''): void
    {
        fwrite($this->socket, $lastBytes);
        fclose($this->socket);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function block(array $headers): string
    {
        return implode('', array_map(HeaderDecoder::encode(...), array_keys($headers), $headers));
    }

    private function receive(Frame $frame): void
    {
        $stream = $frame->stream;
        if ($frame->type === Frame::HEADERS) {
            $this->headers[$stream] = new HeaderDecoder()->decode($frame->content());

            return;
        }
        if ($frame->type !== Frame::DATA) {
            $this->control[] = $frame;

            return;
        }
        $bytes = ($this->partial[$stream] ?? '') . $frame->payload;
        while (strlen($bytes) >= 5 && strlen($bytes) >= (5 + ($length = unpack('N', $bytes, 1)[1]))) {
            $message = substr($bytes, 5, $length);
            $bytes = substr($bytes, 5 + $length);
            $this->messages[$stream][] = $message;
            ($this->onMessage)?->__invoke($this, $stream, $this->headers[$stream][':path'], $message);
        }
        $this->partial[$stream] = $bytes;
        if ($frame->has(Frame::END_STREAM)) {
            $this->finished[$stream] = true;
            ($this->onFinish)?->__invoke($this, $stream);
        }
    }
}
