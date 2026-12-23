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
        $address = preg_replace('#^dns:(?://[^/]*/)?#', '', $endpoint) ?? $endpoint;
        $parts = parse_url(str_contains($address, '://') ? $address : "tcp://{$address}");
        $host = is_array($parts) ? $parts['host'] ?? '' : '';
        if (!is_array($parts) || $host === '') {
            throw new InvalidArgumentException("'{$endpoint}' is not a valid gRPC endpoint (e.g., localhost:50001)");
        }
        $query = [];
        parse_str($parts['query'] ?? '', $query);
        $tls = ($parts['scheme'] ?? '') === 'https' || ($query['tls'] ?? '') === 'true';

        return new self($host, $parts['port'] ?? 443, $tls);
    }

    public function authority(): string
    {
        return "{$this->host}:{$this->port}";
    }
}
