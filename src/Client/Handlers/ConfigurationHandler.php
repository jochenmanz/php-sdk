<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\ConfigurationItem;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\SubscribeConfigurationStream;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Query;
use Psr\Http\Message\ResponseInterface;

class ConfigurationHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Reads configuration items; no `$keys` reads every item the store has.
     *
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     * @return array<string, ConfigurationItem> the items by key
     */
    public function get(string $storeName, array $keys = [], array $metadata = []): array
    {
        return $this->getAsync($storeName, $keys, $metadata)->wait(true);
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     * @return PromiseInterface<array<string, ConfigurationItem>>
     */
    public function getAsync(string $storeName, array $keys = [], array $metadata = []): PromiseInterface
    {
        $query = $this->buildQuery($keys, $metadata);
        $storeName = rawurlencode($storeName);
        return PromiseHandler::handle(
            $this->transport->request('GET', "/v1.0/configuration/{$storeName}", ['query' => $query]),
            static function (ResponseInterface $response): array {
                // @mago-expect analysis:mixed-assignment — JsonHelper::decode mirrors json_decode's mixed result before validation.
                $configuration = JsonHelper::decode($response->getBody()->getContents());
                if (!is_array($configuration)) {
                    throw new \TypeError('Configuration response must decode to an array.');
                }

                return ConfigurationItem::listFromArray($configuration);
            },
        );
    }

    /**
     * Streams configuration changes to `$callback(SubscribeConfigurationResponse $event, SubscribeConfigurationStream
     * $stream)` and blocks until the stream ends or the callback calls `$stream->stop()`, which also unsubscribes on
     * the sidecar. No `$keys` subscribes to every key. This call blocks: run it in a worker process.
     *
     * Unlike the other `...Async` twins, {@see subscribeAsync()} resolves as soon as the stream is open, before any
     * event: call `process()` on the stream it resolves to, to read the events.
     *
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     */
    public function subscribe(
        string $storeName,
        callable $callback,
        array $keys = [],
        array $metadata = [],
    ): SubscribeConfigurationStream {
        $stream = $this->subscribeAsync($storeName, $callback, $keys, $metadata)->wait(true);
        $stream->process();

        return $stream;
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     * @return PromiseInterface<\Dapr\Client\SubscribeConfigurationStream>
     */
    public function subscribeAsync(
        string $storeName,
        callable $callback,
        array $keys = [],
        array $metadata = [],
    ): PromiseInterface {
        $query = $this->buildQuery($keys, $metadata);
        $unsubscribe = $this->unsubscriber($storeName);
        $storeName = rawurlencode($storeName);
        return PromiseHandler::handle($this->transport->request('GET', "/v1.0/configuration/{$storeName}/subscribe", [
            'query' => $query,
            'stream' => true,
            'unbounded' => true,
        ]), static fn(ResponseInterface $response): SubscribeConfigurationStream => new SubscribeConfigurationStream($response->getBody(), $callback(...), $unsubscribe));
    }

    /**
     * Ends a subscription on the sidecar. {@see SubscribeConfigurationStream::stop()} calls it for you.
     *
     * @return bool whether the sidecar ended it
     */
    public function unsubscribe(string $storeName, string $subscriptionId): bool
    {
        return $this->unsubscribeAsync($storeName, $subscriptionId)->wait(true);
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function unsubscribeAsync(string $storeName, string $subscriptionId): PromiseInterface
    {
        $path =
            '/v1.0/configuration/' . rawurlencode($storeName) . '/' . rawurlencode($subscriptionId) . '/unsubscribe';

        return PromiseHandler::handle(
            $this->transport->request('GET', $path),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() < 300,
        );
    }

    /**
     * @return \Closure(string): bool
     */
    private function unsubscriber(string $storeName): \Closure
    {
        return fn(string $subscriptionId): bool => $this->unsubscribe($storeName, $subscriptionId);
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     */
    private function buildQuery(array $keys, array $metadata): string
    {
        $query = ['key' => array_map(strval(...), array_values($keys))];
        $metadata = array_map(static fn(string|int|float|bool|null $value): string => (string) $value, $metadata);

        return Query::build($query + MetadataQuery::from($metadata), PHP_QUERY_RFC3986);
    }
}
