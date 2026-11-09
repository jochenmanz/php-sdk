<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\SubscribeConfigurationStream;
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
        $query = $this->buildQuery($keys, $metadata);
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/configuration/{$storeName}", ['query' => $query]),
            fn(ResponseInterface $response): array => JsonHelper::decode($response->getBody()->getContents()),
        );
    }

    public function subscribe(
        string $storeName,
        callable $callback,
        array $keys = [],
        array $metadata = [],
    ): SubscribeConfigurationStream {
        $query = $this->buildQuery($keys, $metadata);
        $storeName = rawurlencode($storeName);
        $response = $this->httpClient->get("/v1.0/configuration/{$storeName}/subscribe", [
            'query' => $query,
            'stream' => true,
        ]);
        $stream = new SubscribeConfigurationStream($response->getBody(), $callback(...));
        $stream->process();
        return $stream;
    }

    public function subscribeAsync(
        string $storeName,
        callable $callback,
        array $keys = [],
        array $metadata = [],
    ): PromiseInterface {
        $query = $this->buildQuery($keys, $metadata);
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/configuration/{$storeName}/subscribe", [
                'query' => $query,
                'stream' => true,
            ]),
            fn(ResponseInterface $response): SubscribeConfigurationStream => new SubscribeConfigurationStream($response->getBody(), $callback(...)),
        );
    }

    public function subscribeWithKeys(
        string $storeName,
        array $keys,
        callable $callback,
    ): SubscribeConfigurationStream {
        return $this->subscribe($storeName, $callback, keys: $keys);
    }

    public function subscribeWithMetadata(
        string $storeName,
        array $keys,
        array $metadata,
        callable $callback,
    ): SubscribeConfigurationStream {
        return $this->subscribe($storeName, $callback, keys: $keys, metadata: $metadata);
    }

    private function buildQuery(array $keys, array $metadata): string
    {
        $parts = [];
        foreach ($keys as $key) {
            $parts[] = 'key=' . rawurlencode((string)$key);
        }
        foreach ($metadata as $mk => $mv) {
            $parts[] = 'metadata.' . rawurlencode((string)$mk) . '=' . rawurlencode((string)$mv);
        }
        return implode('&', $parts);
    }
}
