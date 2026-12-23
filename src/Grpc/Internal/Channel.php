<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

use Dapr\Client\SidecarConfig;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\GrpcException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\GrpcStatus;
use Dapr\Grpc\Internal\Http2\Connection;
use Dapr\Grpc\Internal\Http2\Stream;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * The gRPC calls to the sidecar, over one connection. A lost connection stays lost: whoever owns the channel opens a
 * new one.
 *
 * @internal
 */
final readonly class Channel
{
    private const float CONNECT_TIMEOUT = 5.0;

    private Codec $codec;

    public function __construct(
        private Connection $connection,
        #[\SensitiveParameter]
        private ?string $apiToken = null,
    ) {
        $this->codec = new Codec();
    }

    /**
     * @throws \Dapr\Exceptions\ConnectionFailed when the sidecar cannot be reached
     */
    public static function open(SidecarConfig $config): self
    {
        return new self(
            Connection::open(Endpoint::parse($config->grpcEndpoint), self::CONNECT_TIMEOUT),
            $config->apiToken,
        );
    }

    /**
     * Calls a method that has one request and one response, and waits for it.
     *
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     *
     * @throws GrpcException when the sidecar answers with an error
     * @throws SidecarUnavailable when the connection is lost
     */
    public function unary(string $path, array $request, float $timeout = 60.0): array
    {
        [$input, $output] = Schema::RPCS[$path];

        return $this->codec->decode($output, $this->send($path, $this->codec->encode($input, $request), $timeout));
    }

    /**
     * As {@see unary()}, for messages that are encoded already.
     *
     * @throws GrpcException when the sidecar answers with an error
     * @throws SidecarUnavailable when the connection is lost
     */
    public function send(string $path, string $request, float $timeout = 60.0): string
    {
        $stream = $this->connection->call($path, $this->headers(), $timeout);
        try {
            $stream->send($request);
            $stream->finish();
            $response = Await::polled($stream->next()) ?? throw new GrpcException(
                GrpcStatus::INTERNAL,
                'The sidecar sent no response',
            );
            // The call has succeeded only when its status, which comes last, says so
            Await::polled($stream->next());

            return $response;
        } finally {
            $stream->cancel(); // does nothing unless the wait was cut short
        }
    }

    /**
     * Calls a method that answers one request with any number of messages.
     *
     * @param array<string, mixed> $request
     */
    public function serverStream(string $path, array $request): Stream
    {
        $stream = $this->connection->call($path, $this->headers());
        $stream->send($this->codec->encode(Schema::RPCS[$path][0], $request));
        $stream->finish();

        return $stream;
    }

    public function acceptsCalls(): bool
    {
        return $this->connection->acceptsCalls();
    }

    public function isDraining(): bool
    {
        return $this->connection->isDraining();
    }

    /**
     * Fulfilled once the channel takes no new calls although nothing went wrong, and rejected when it is lost.
     *
     * @return PromiseInterface<null, mixed>
     */
    public function closing(): PromiseInterface
    {
        return $this->connection->closing();
    }

    public function close(): void
    {
        $this->connection->close();
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return $this->apiToken === null ? [] : ['dapr-api-token' => $this->apiToken];
    }
}
