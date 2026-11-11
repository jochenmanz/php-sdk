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

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     * @return array<array-key, mixed>
     */
    public function getConfiguration(string $storeName, array $keys = [], array $metadata = []): array
    {
        // Guzzle's PromiseInterface::wait() does not preserve the transform's return type.
        // @mago-expect analysis:mixed-return-statement — PromiseInterface::wait() is typed as mixed.
        return $this->getConfigurationAsync($storeName, $keys, $metadata)->wait(true);
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     */
    public function getConfigurationAsync(string $storeName, array $keys = [], array $metadata = []): PromiseInterface
    {
        $query = $this->buildQuery($keys, $metadata);
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/configuration/{$storeName}", ['query' => $query]),
            static function (ResponseInterface $response): array {
                // @mago-expect analysis:mixed-assignment — JsonHelper::decode mirrors json_decode's mixed result before validation.
                $configuration = JsonHelper::decode($response->getBody()->getContents());
                if (!is_array($configuration)) {
                    throw new \TypeError('Configuration response must decode to an array.');
                }

                return $configuration;
            },
        );
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     */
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

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     */
    public function subscribeAsync(
        string $storeName,
        callable $callback,
        array $keys = [],
        array $metadata = [],
    ): PromiseInterface {
        $query = $this->buildQuery($keys, $metadata);
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle($this->httpClient->getAsync("/v1.0/configuration/{$storeName}/subscribe", [
            'query' => $query,
            'stream' => true,
        ]), static fn(ResponseInterface $response): SubscribeConfigurationStream => new SubscribeConfigurationStream($response->getBody(), $callback(...)));
    }

    /** @param array<array-key, string|int|float|bool|null> $keys */
    public function subscribeWithKeys(string $storeName, array $keys, callable $callback): SubscribeConfigurationStream
    {
        return $this->subscribe($storeName, $callback, keys: $keys);
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     */
    public function subscribeWithMetadata(
        string $storeName,
        array $keys,
        array $metadata,
        callable $callback,
    ): SubscribeConfigurationStream {
        return $this->subscribe($storeName, $callback, keys: $keys, metadata: $metadata);
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     */
    private function buildQuery(array $keys, array $metadata): string
    {
        $parts = [];
        foreach ($keys as $key) {
            $parts[] = 'key=' . rawurlencode((string) $key);
        }
        foreach ($metadata as $mk => $mv) {
            $parts[] = 'metadata.' . rawurlencode((string) $mk) . '=' . rawurlencode((string) $mv);
        }
        return implode('&', $parts);
    }
}
