<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\Internal\MetadataQuery;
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
        $storeName = PathSegment::encode($storeName, 'storeName');
        $key = PathSegment::encode($key, 'key');
        return PromiseHandler::handle($this->transport->request('GET', "/v1.0/secrets/{$storeName}/{$key}", [
            'query' => MetadataQuery::from($metadata),
        ]), self::decodeJson(...));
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
        $storeName = PathSegment::encode($storeName, 'storeName');
        return PromiseHandler::handle($this->transport->request('GET', "/v1.0/secrets/{$storeName}/bulk", [
            'query' => MetadataQuery::from($metadata),
        ]), static fn(ResponseInterface $response): array => self::decodeJson($response) ?? []);
    }

    private static function decodeJson(ResponseInterface $response): ?array
    {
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
