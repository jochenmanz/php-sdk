<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

class ConfigurationHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    public function getConfiguration(string $storeName, array $keys = [], array $metadata = []): array
    {
        return $this->getConfigurationAsync($storeName, $keys, $metadata)->wait(true);
    }

    public function getConfigurationAsync(string $storeName, array $keys = [], array $metadata = []): PromiseInterface
    {
        $query = [];
        if ($keys !== []) {
            $query['key'] = $keys;
        }
        if ($metadata !== []) {
            $query = array_merge($query, ...array_map(
                fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                array_keys($metadata),
                $metadata,
            ));
        }

        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/configuration/{$storeName}", ['query' => $query]),
            fn(ResponseInterface $response): array => JsonHelper::decode($response->getBody()->getContents()),
        );
    }
}
