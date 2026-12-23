<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

use InvalidArgumentException;

/**
 * Parsed gRPC endpoint address for the sidecar.
 *
 * @internal
 */
final readonly class Endpoint
{
    public function __construct(
        public string $host,
        public int $port,
        public bool $tls = false,
    ) {}

    /**
     * Parses `DAPR_GRPC_ENDPOINT` in any form supported by Dapr SDKs: `https://dapr.example.com`, `localhost:50001`,
     * `dns:sidecar:50001`, or `sidecar:443?tls=true`. Defaults to port 443 when omitted.
     *
     * @throws InvalidArgumentException when the endpoint specifies no host
     */
    public static function parse(string $endpoint): self
    {
        $address = preg_replace('#^dns:(?://[^/]*/)?#i', '', $endpoint) ?? $endpoint;
        $parts = parse_url(str_contains($address, '://') ? $address : "http://{$address}");
        if (!is_array($parts) || !array_key_exists('host', $parts)) {
            throw new InvalidArgumentException("'{$endpoint}' is not a valid gRPC endpoint (e.g., localhost:50001)");
        }
        $query = [];
        parse_str($parts['query'] ?? '', $query);
        $scheme = strtolower($parts['scheme'] ?? '');
        $tls = $query['tls'] ?? 'false';
        if (
            !in_array($scheme, ['http', 'https', 'grpc', 'grpcs'], true)
            || !in_array($tls, ['true', 'false'], true)
            || ($parts['port'] ?? 443) === 0
            || array_key_exists('user', $parts)
        ) {
            throw new InvalidArgumentException('Invalid gRPC scheme, credentials, port or TLS option');
        }

        return new self(
            $parts['host'],
            $parts['port'] ?? 443,
            $tls === 'true' || in_array($scheme, ['https', 'grpcs'], true),
        );
    }

    public function authority(): string
    {
        return "{$this->host}:{$this->port}";
    }
}
