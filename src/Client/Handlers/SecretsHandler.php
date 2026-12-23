<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\Internal\MetadataQuery;

class SecretsHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Reads one secret.
     *
     * @param array<array-key, mixed> $metadata
     *
     * @return array<array-key, mixed>|null the secret's values by name (most stores have one, under the key
     *                                      itself), or `null` when the sidecar answers without a secret
     *
     * @throws DaprException when the sidecar cannot read the secret
     */
    public function get(string $storeName, string $key, array $metadata = []): ?array
    {
        return $this->read($storeName, $key, $metadata);
    }

    /**
     * Reads every secret the app may access.
     *
     * @param array<array-key, mixed> $metadata
     *
     * @return array<array-key, mixed> the values of each secret (as in {@see get()}) by key
     *
     * @throws DaprException when the sidecar cannot read the secrets
     */
    public function getBulk(string $storeName, array $metadata = []): array
    {
        return $this->read($storeName, 'bulk', $metadata) ?? [];
    }

    /**
     * @param array<array-key, mixed> $metadata
     *
     * @return array<array-key, mixed>|null
     */
    private function read(string $storeName, string $key, array $metadata): ?array
    {
        $storeName = PathSegment::encode($storeName, 'storeName');
        $key = PathSegment::encode($key, 'key');
        $response = Await::response($this->transport, 'GET', "/v1.0/secrets/{$storeName}/{$key}", [
            'query' => MetadataQuery::from($metadata),
        ]);
        $body = $response->getBody()->getContents();
        $trimmed = trim($body);
        if ($trimmed === '' || $trimmed === 'null') {
            return null;
        }

        /** @var array<array-key, mixed>|int|float|string|bool|null $decoded json_decode(..., true) return types. */
        $decoded = ResponseJson::parse($response, $trimmed, 'a JSON object or null');
        if (is_array($decoded) || $decoded === null) {
            return $decoded;
        }

        throw MalformedResponse::expected('a JSON object or null', $response, $body);
    }
}
