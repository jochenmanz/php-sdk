<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Grpc\Internal\Endpoint;

/**
 * Opens the socket of a {@see Connection} without blocking sibling tasks. Only the DNS lookup blocks.
 *
 * @internal
 */
final readonly class Dialer
{
    /** Seconds between two looks at a socket that is still connecting. */
    private const float PAUSE = 0.002;

    /** @var resource */
    private mixed $context;

    private float $deadline;

    /**
     * @param float $timeout seconds for the TCP connection and the TLS handshake together
     */
    public function __construct(
        private Endpoint $endpoint,
        float $timeout,
    ) {
        $this->deadline = (hrtime(true) / 1e9) + $timeout;
        $this->context = stream_context_create([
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
    }

    /**
     * @return resource
     *
     * @throws ConnectionFailed when the sidecar cannot be reached
     */
    public function dial(): mixed
    {
        $socket = $this->connect();
        try {
            if ($this->endpoint->tls) {
                $this->secure($socket);
            }
        } catch (\Throwable $failure) {
            fclose($socket);
            throw $failure;
        }

        return $socket;
    }

    /**
     * @return resource
     */
    private function connect(): mixed
    {
        $socket = $this->open(STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT)[0];
        try {
            while ($socket !== false && !self::isSettled($socket)) {
                $this->pause();
            }
        } catch (\Throwable $failure) {
            $socket === false || fclose($socket);
            throw $failure;
        }
        if ($socket !== false && stream_socket_get_name($socket, true) !== false) {
            return $socket;
        }
        // An asynchronous attempt tries one address and gives no reason. This one fails just as fast, tries the others
        // that a host name may have, and says why.
        [$socket, $reason] = $this->open(STREAM_CLIENT_CONNECT);

        return $socket === false
            ? throw new ConnectionFailed("The sidecar's gRPC port could not be reached: {$reason}")
            : $socket;
    }

    /**
     * @return array{resource|false, string} the socket, and the reason when there is none
     */
    private function open(int $flags): array
    {
        return self::explained(fn(): mixed => stream_socket_client(
            "tcp://{$this->endpoint->authority()}",
            timeout: $this->left(),
            flags: $flags,
            context: $this->context,
        ));
    }

    /**
     * @param resource $socket
     */
    private static function isSettled(mixed $socket): bool
    {
        [$read, $write, $except] = [[], [$socket], []];

        return self::explained(static fn(): int|false => stream_select($read, $write, $except, 0, 0))[0] !== 0;
    }

    /**
     * @param resource $socket
     */
    private function secure(mixed $socket): void
    {
        stream_set_blocking($socket, false);
        do {
            [$isSecure, $reason] = self::explained(
                static fn(): int|bool => stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT),
            );
            if ($isSecure === false) {
                throw new ConnectionFailed("The TLS handshake with the gRPC endpoint failed: {$reason}");
            }
            if ($isSecure === 0) {
                $this->pause();
            }
        } while ($isSecure === 0);
        if ((stream_get_meta_data($socket)['crypto']['alpn_protocol'] ?? null) !== 'h2') {
            throw new ConnectionFailed('The gRPC endpoint did not negotiate HTTP/2 over TLS');
        }
    }

    private function pause(): void
    {
        $left = $this->left();
        if ($left <= 0.0) {
            throw new ConnectionFailed("The sidecar's gRPC port did not accept the connection in time");
        }
        Concurrent::delay(min(self::PAUSE, $left));
    }

    private function left(): float
    {
        return max(0.0, $this->deadline - (hrtime(true) / 1e9));
    }

    /**
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return array{T, string} the result and the warnings PHP raised
     */
    private static function explained(\Closure $call): array
    {
        $reasons = [];
        set_error_handler(static function (int $_, string $message) use (&$reasons): bool {
            $reasons[] = $message;

            return true;
        });
        try {
            return [$call(), implode('; ', $reasons)];
        } finally {
            restore_error_handler();
        }
    }
}
