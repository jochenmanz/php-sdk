<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Closure;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Grpc\Internal\Codec;

/**
 * Listens on a local port and answers every gRPC call with an empty message, unless told otherwise. Driven by the scheduler, like
 * {@see GrpcServer}.
 */
final class GrpcListener implements Ticker
{
    public readonly int $port;

    /** @var list<GrpcServer> */
    public array $connections = [];

    /** @var resource */
    private $server;

    /** @var resource|null a connection whose TLS handshake is under way */
    private $pending = null;

    /**
     * @param ?string $certificate PEM file with a certificate and its key; plain text when omitted
     * @param Closure(GrpcServer, int, string, string): void|null $onMessage answers instead, as in {@see GrpcServer}
     * @param Closure(GrpcServer, int): void|null $onFinish as in {@see GrpcServer}
     */
    public function __construct(
        private readonly ?string $certificate = null,
        string $protocol = 'h2',
        private readonly ?Closure $onMessage = null,
        private readonly ?Closure $onFinish = null,
    ) {
        $context = stream_context_create(['ssl' => ['local_cert' => $certificate, 'alpn_protocols' => $protocol]]);
        $flags = STREAM_SERVER_BIND | STREAM_SERVER_LISTEN;
        $this->server = stream_socket_server('tcp://127.0.0.1:0', flags: $flags, context: $context);
        stream_set_blocking($this->server, false);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($this->server, false), ':'), 1);
        Scheduler::get()->attach($this);
    }

    #[\Override]
    public function tick(): void
    {
        $this->pending ??= @stream_socket_accept($this->server, 0) ?: null;
        if ($this->pending === null) {
            return;
        }
        stream_set_blocking($this->pending, false);
        $isReady = $this->certificate === null
            ? true
            : @stream_socket_enable_crypto($this->pending, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
        if ($isReady === true) {
            $this->connections[] = new GrpcServer($this->onMessage ?? static function (GrpcServer $server, int $stream): void {
                $server->respond($stream, new Codec()->encode('CompleteTaskResponse', []));
                $server->end($stream);
            }, onFinish: $this->onFinish, accepted: $this->pending);
        }
        if ($isReady !== 0) {
            $this->pending = null;
        }
    }

    #[\Override]
    public function inFlight(): int
    {
        return 0;
    }
}
