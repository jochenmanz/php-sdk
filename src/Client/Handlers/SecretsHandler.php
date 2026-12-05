<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class SecretsHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    public function get(string $storeName, string $key, array $metadata = []): ?array
    {
        return Await::on($this->getRequest($storeName, $key, $metadata), $this->transport);
    }

    /**
     * @return PromiseInterface<array<array-key, mixed>|null>
     */
    private function getRequest(string $storeName, string $key, array $metadata = []): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        $key = rawurlencode($key);
        return PromiseHandler::handle(
            $this->transport->request('GET', "/v1.0/secrets/{$storeName}/{$key}", [
                'query' => MetadataQuery::from($metadata),
            ]),
            static fn(ResponseInterface $response): ?array => self::decodeJson($response->getBody()->getContents()),
        );
    }

    public function getBulk(string $storeName, array $metadata = []): array
    {
        return Await::on($this->getBulkRequest($storeName, $metadata), $this->transport);
    }

    /**
     * @return PromiseInterface<array<array-key, mixed>>
     */
    private function getBulkRequest(string $storeName, array $metadata = []): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        return PromiseHandler::handle($this->transport->request('GET', "/v1.0/secrets/{$storeName}/bulk", [
            'query' => MetadataQuery::from($metadata),
        ]), static fn(ResponseInterface $response): array => self::decodeJson($response->getBody()->getContents()) ?? []);
    }

    private static function decodeJson(string $json): ?array
    {
        $trimmed = trim($json);
        if ($trimmed === '' || $trimmed === 'null') {
            return null;
        }

        /** @var array<array-key, mixed>|int|float|string|bool|null $decoded json_decode(..., true) return types. */
        $decoded = JsonHelper::decode($trimmed);
        if (is_array($decoded) || $decoded === null) {
            return $decoded;
        }

        throw new \TypeError('Decoded secret response must be an array or null.');
    }
}
