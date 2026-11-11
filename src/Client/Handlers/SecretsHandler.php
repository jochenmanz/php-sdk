<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class SecretsHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    public function getSecret(string $storeName, string $key, array $metadata = []): ?array
    {
        // @mago-expect analysis:mixed-return-statement — PromiseInterface has no result type; the transform returns ?array.
        return $this->getSecretAsync($storeName, $key, $metadata)->wait();
    }

    public function getSecretAsync(string $storeName, string $key, array $metadata = []): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        $key = rawurlencode($key);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/secrets/{$storeName}/{$key}", [
                'query' => $metadata !== []
                    ? array_merge(...array_map(
                        static fn(int|string $key, mixed $value): array => ["metadata.{$key}" => $value],
                        array_keys($metadata),
                        $metadata,
                    ))
                    : [],
            ]),
            static fn(ResponseInterface $response): ?array => self::decodeJson($response->getBody()->getContents()),
        );
    }

    public function getBulkSecret(string $storeName, array $metadata = []): array
    {
        // @mago-expect analysis:mixed-return-statement — PromiseInterface has no result type; the public method requires array.
        return $this->getBulkSecretAsync($storeName, $metadata)->wait();
    }

    public function getBulkSecretAsync(string $storeName, array $metadata = []): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/secrets/{$storeName}/bulk", [
                'query' => $metadata !== []
                    ? array_merge(...array_map(
                        static fn(int|string $key, mixed $value): array => ["metadata.{$key}" => $value],
                        array_keys($metadata),
                        $metadata,
                    ))
                    : [],
            ]),
            static fn(ResponseInterface $response): ?array => self::decodeJson($response->getBody()->getContents()),
        );
    }

    private static function decodeJson(string $json): ?array
    {
        // @infection-ignore-all — trim() is defensive for empty responses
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
