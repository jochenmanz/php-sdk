<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * Where this app's sidecar listens and how to authenticate, read from the environment the way every Dapr SDK reads
 * it. The HTTP client ({@see DaprHttpClient}) and the workflow runtime's gRPC connection both use it, so one set of
 * variables configures both.
 */
// @mago-expect lint:cyclomatic-complexity — one reader for the five DAPR_* variables and their fallbacks
final readonly class SidecarConfig
{
    public function __construct(
        public string $httpEndpoint = 'http://localhost:3500',
        public string $grpcHost = 'localhost',
        public string $grpcPort = '50001',
        public bool $grpcTls = false,
        #[\SensitiveParameter]
        public ?string $apiToken = null,
    ) {}

    /**
     * - HTTP: `DAPR_HTTP_ENDPOINT` (such as `https://dapr.example.com`), otherwise `http://localhost:$DAPR_HTTP_PORT`
     *   (default 3500).
     * - gRPC: `DAPR_GRPC_ENDPOINT` (`host:port`, `http://host:port` or `https://host:port`; `https` and port 443 mean
     *   TLS), otherwise `localhost:$DAPR_GRPC_PORT` (default 50001).
     * - `DAPR_API_TOKEN`, sent on every call when set.
     *
     * @throws \InvalidArgumentException when `DAPR_GRPC_ENDPOINT` names no host
     */
    public static function fromEnvironment(): self
    {
        [$host, $port, $tls] = self::grpc(self::env('DAPR_GRPC_ENDPOINT'), self::env('DAPR_GRPC_PORT'));

        return new self(self::httpEndpoint(), $host, $port, $tls, self::env('DAPR_API_TOKEN'));
    }

    /** @internal */
    public static function forHttp(): self
    {
        return new self(httpEndpoint: self::httpEndpoint(), apiToken: self::env('DAPR_API_TOKEN'));
    }

    private static function httpEndpoint(): string
    {
        $endpoint = self::env('DAPR_HTTP_ENDPOINT');

        return $endpoint !== null
            ? rtrim($endpoint, '/')
            : 'http://localhost:' . (self::env('DAPR_HTTP_PORT') ?? '3500');
    }

    /**
     * @return array{string, string, bool}
     */
    private static function grpc(?string $endpoint, ?string $port): array
    {
        if ($endpoint === null) {
            return ['localhost', $port ?? '50001', false];
        }

        $parts = parse_url(str_contains($endpoint, '://') ? $endpoint : 'dns://' . $endpoint);
        $host = is_array($parts) ? $parts['host'] ?? '' : '';
        if (!is_array($parts) || $host === '') {
            throw new \InvalidArgumentException('DAPR_GRPC_ENDPOINT names no host');
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $tls = $scheme === 'https' || $scheme !== 'http' && ($parts['port'] ?? null) === 443;

        return [$host, (string) ($parts['port'] ?? ($tls ? 443 : 50_001)), $tls];
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? null : $value;
    }
}
