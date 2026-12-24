<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

use Dapr\Client\SidecarConfig;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Grpc\Internal\Http2\Connection;
use Dapr\Grpc\Internal\Http2\Stream;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Log\LoggerInterface;

/**
 * Manages gRPC calls to the sidecar over a single HTTP/2 connection. Lost connections are not reopened; the owner must
 * open a new channel.
 *
 * @internal
 */
// @mago-expect lint:too-many-methods — the call shapes of gRPC and the state of the connection
final readonly class Channel
{
    private const float CONNECT_TIMEOUT = 5.0;

    private Codec $codec;

    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers sent with every call
     */
    public function __construct(
        private Connection $connection,
        #[\SensitiveParameter]
        ?string $apiToken = null,
        array $headers = [],
    ) {
        $this->codec = new Codec();
        $this->headers = $apiToken === null ? $headers : ['dapr-api-token' => $apiToken] + $headers;
    }

    /**
     * @param array<string, string> $headers sent with every call
     *
     * @throws \Dapr\Exceptions\ConnectionFailed when the sidecar cannot be reached
     */
    public static function open(
        SidecarConfig $config,
        float $connectTimeout = self::CONNECT_TIMEOUT,
        array $headers = [],
    ): self {
        $connection = Connection::open(Endpoint::parse($config->grpcEndpoint), $connectTimeout);

        return new self($connection, $config->apiToken, $headers);
    }

    /**
     * Opens the channel of a worker that runs code of the app, which may block for any time.
     *
     * @throws \Dapr\Exceptions\ConnectionFailed when the sidecar cannot be reached
     */
    public static function openForBlockingWork(SidecarConfig $config, LoggerInterface $logger): self
    {
        $connection = Connection::openRelayed(Endpoint::parse($config->grpcEndpoint), self::CONNECT_TIMEOUT, $logger);

        return new self($connection, $config->apiToken);
    }

    /**
     * Executes a unary RPC and awaits the response.
     *
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     *
     * @throws GrpcException when the sidecar returns an error status
     * @throws SidecarUnavailable when the connection is lost
     */
    public function unary(string $path, array $request, ?float $timeout = 60.0): array
    {
        [$input, $output] = Schema::RPCS[$path];

        return $this->codec->decode($output, $this->send($path, $this->codec->encode($input, $request), $timeout));
    }

    /**
     * Same as {@see unary()}, for pre-encoded protobuf payloads.
     *
     * @throws GrpcException when the sidecar returns an error status
     * @throws SidecarUnavailable when the connection is lost
     */
    public function send(string $path, string $request, ?float $timeout = 60.0): string
    {
        $stream = $this->connection->call($path, $this->headers, $timeout);
        try {
            $stream->send($request);
            $stream->finish();
            $response = Await::polled($stream->next()) ?? throw new GrpcException(
                GrpcStatus::INTERNAL,
                'The sidecar sent no response',
            );
            // A gRPC call succeeds only once its trailing status arrives with OK.
            if (Await::polled($stream->next()) !== null) {
                throw new GrpcException(GrpcStatus::INTERNAL, 'The sidecar sent multiple responses to a unary call');
            }

            return $response;
        } finally {
            $stream->cancel(); // no-op if the call already completed
        }
    }

    /**
     * Initiates a server-streaming RPC.
     *
     * @param array<string, mixed> $request
     */
    public function serverStream(string $path, array $request): Stream
    {
        $stream = $this->connection->call($path, $this->headers);
        $stream->send($this->codec->encode(Schema::RPCS[$path][0], $request));
        $stream->finish();

        return $stream;
    }

    /**
     * Opens a call in which both sides send any number of messages, encoded with {@see encode()}.
     */
    public function bidirectionalStream(string $path): Stream
    {
        return $this->connection->call($path, $this->headers);
    }

    /**
     * @param array<string, mixed> $request
     */
    public static function encode(string $path, array $request): string
    {
        return new Codec()->encode(Schema::RPCS[$path][0], $request);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(string $path, string $response): array
    {
        return new Codec()->decode(Schema::RPCS[$path][1], $response);
    }

    public function requireConcurrentStreams(int $minimum): void
    {
        $this->connection->requireConcurrentStreams($minimum);
    }

    public function acceptsCalls(): bool
    {
        return $this->connection->acceptsCalls();
    }

    /**
     * Whether the sidecar has announced the end of the connection, which may have come since.
     */
    public function hasDrained(): bool
    {
        return $this->connection->hasDrained();
    }

    /**
     * Whether the sidecar has answered any call on this connection.
     */
    public function hasAnswered(): bool
    {
        return $this->connection->hasAnswered();
    }

    /**
     * Fulfilled when the channel stops accepting new calls during a graceful drain; rejected if the connection is lost.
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
     * @return array<string, mixed> without the headers, which hold the API token
     */
    public function __debugInfo(): array
    {
        return ['connection' => $this->connection];
    }
}
