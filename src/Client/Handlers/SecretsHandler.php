<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Deserialization\IDeserializer;
use Dapr\Serialization\ISerializer;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class SecretsHandler
{
    public function __construct(
        private Client $httpClient,
        private ISerializer $serializer,
        private IDeserializer $deserializer,
        private PromiseHandler $promiseHandler,
    ) {}

    public function getSecret(string $storeName, string $key, array $metadata = []): array|null
    {
        return $this->getSecretAsync($storeName, $key, $metadata)->wait();
    }

    public function getSecretAsync(string $storeName, string $key, array $metadata = []): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        $key = rawurlencode($key);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/secrets/{$storeName}/{$key}", [
                'query' => $metadata !== [] ? array_merge(...array_map(
                    fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                    array_keys($metadata),
                    $metadata,
                )) : [],
            ]),
            fn(ResponseInterface $response): ?array => $this->deserializer->fromJson(
                'array',
                $response->getBody()->getContents(),
            ),
        );
    }

    public function getBulkSecret(string $storeName, array $metadata = []): array
    {
        return $this->getBulkSecretAsync($storeName, $metadata)->wait();
    }

    public function getBulkSecretAsync(string $storeName, array $metadata = []): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/secrets/{$storeName}/bulk", [
                'query' => $metadata !== [] ? array_merge(...array_map(
                    fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                    array_keys($metadata),
                    $metadata,
                )) : [],
            ]),
            fn(ResponseInterface $response): ?array => $this->deserializer->fromJson(
                'array',
                $response->getBody()->getContents(),
            ),
        );
    }
}
