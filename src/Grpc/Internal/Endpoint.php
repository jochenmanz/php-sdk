<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal;

use InvalidArgumentException;

/**
 * Where the sidecar serves gRPC.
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
     * Reads the forms `DAPR_GRPC_ENDPOINT` may have in every Dapr SDK: `https://dapr.example.com`, `localhost:50001`,
     * `dns:sidecar:50001` or `sidecar:443?tls=true`. Without a port it is 443.
     *
     * @throws InvalidArgumentException when it names no host
     */
    public static function parse(string $endpoint): self
    {
        $address = preg_replace('#^dns:(?://[^/]*/)?#', '', $endpoint) ?? $endpoint;
        $parts = parse_url(str_contains($address, '://') ? $address : "tcp://{$address}");
        $host = is_array($parts) ? $parts['host'] ?? '' : '';
        if (!is_array($parts) || $host === '') {
            throw new InvalidArgumentException("'{$endpoint}' is no gRPC endpoint, such as localhost:50001");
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
