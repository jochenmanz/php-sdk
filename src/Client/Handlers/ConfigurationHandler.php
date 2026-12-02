<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\ConfigurationItem;
use Dapr\Client\ConfigurationSubscription;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\SubscribeConfigurationStream;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Exceptions\ConfigurationStreamUnsupported;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Query;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:too-many-methods — a blocking and an async twin per operation, plus the deprecated stream's migration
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
                // The sidecar answers 204 without a body when none of the requested keys exist
                if ($response->getStatusCode() === 204) {
                    return [];
                }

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
     * Registers a subscription to configuration changes; no `$keys` subscribes to every key of the store. The sidecar
     * then POSTs each change to the app's `/configuration/{store}/{key}` route, which a mounted
     * {@see \Dapr\AppCallback\ConfigurationReceiver} serves, so the sidecar needs an app channel (`--app-port`).
     *
     * The subscription lasts until {@see unsubscribe()} ends it or the sidecar restarts. Keep its ID, or unsubscribe in
     * a `finally` block: a subscription whose ID is lost keeps calling the app. A registration is never retried
     * automatically, because a lost answer may still have registered one; when the call fails without a response,
     * treat the outcome as unknown.
     *
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     *
     * @throws DaprException when the sidecar rejects it, for example `ERR_APP_CHANNEL_NIL` without an app channel, or
     *                       answers without a subscription ID
     */
    public function register(string $storeName, array $keys = [], array $metadata = []): ConfigurationSubscription
    {
        return $this->registerAsync($storeName, $keys, $metadata)->wait(true);
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     * @return PromiseInterface<ConfigurationSubscription>
     */
    public function registerAsync(string $storeName, array $keys = [], array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', self::subscribePath($storeName), [
                'query' => $this->buildQuery($keys, $metadata),
            ]),
            static function (ResponseInterface $response) use ($storeName): ConfigurationSubscription {
                $body = (string) $response->getBody();
                // @mago-expect analysis:mixed-assignment — decoded JSON; the ID is checked below
                $registration = JsonHelper::decode($body);
                $id = self::registrationId($registration);
                if ($id === null) {
                    throw new DaprException(
                        "The sidecar answered the configuration subscription of store '{$storeName}' without a "
                        . 'subscription ID, so it cannot be unsubscribed',
                        $response->getStatusCode(),
                        statusCode: $response->getStatusCode(),
                        responseBody: $body,
                    );
                }

                return new ConfigurationSubscription($storeName, $id);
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
     * Dapr 1.19 does not stream over HTTP: it answers with a finite JSON registration and delivers changes to the app.
     * This method then unsubscribes that registration and throws {@see ConfigurationStreamUnsupported}. Only a
     * transport that really streams Server-Sent Events still works.
     *
     * @deprecated use {@see register()} with a mounted {@see \Dapr\AppCallback\ConfigurationReceiver}; the stream
     *             is removed in the next major version
     *
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     *
     * @throws ConfigurationStreamUnsupported when the sidecar answers with a finite JSON registration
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
     * Rejects with {@see ConfigurationStreamUnsupported} when the sidecar answers with a finite JSON registration.
     *
     * @deprecated use {@see registerAsync()} with a mounted {@see \Dapr\AppCallback\ConfigurationReceiver}
     *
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
        return PromiseHandler::handle(
            $this->transport->request('GET', self::subscribePath($storeName), [
                'query' => $this->buildQuery($keys, $metadata),
                'stream' => true,
                'unbounded' => true,
            ]),
            function (ResponseInterface $response) use ($storeName, $callback): SubscribeConfigurationStream {
                if (self::isFiniteRegistration($response)) {
                    $this->rejectFiniteRegistration($storeName, $response);
                }

                // @mago-expect analysis:deprecated-class — the deprecated stream API builds its own deprecated stream
                return new SubscribeConfigurationStream(
                    $response->getBody(),
                    $callback(...),
                    $this->unsubscriber($storeName),
                );
            },
        );
    }

    /**
     * Ends a subscription on the sidecar. {@see SubscribeConfigurationStream::stop()} calls it for you. It is never
     * retried automatically: a repeat after a lost answer reports that the subscription does not exist, which hides
     * whether the first call ended it. When the call fails without a response, treat the outcome as unknown.
     *
     * @return bool true only when the sidecar answers with HTTP 2xx and a JSON boolean ok of true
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
            static function (ResponseInterface $response): bool {
                $status = $response->getStatusCode();
                if ($status < 200 || $status >= 300) {
                    return false;
                }

                /** @var mixed $result */
                $result = json_decode($response->getBody()->getContents(), true);
                return is_array($result) && ($result['ok'] ?? null) === true;
            },
        );
    }

    /**
     * @return \Closure(string): bool
     */
    private function unsubscriber(string $storeName): \Closure
    {
        return fn(string $subscriptionId): bool => $this->unsubscribe($storeName, $subscriptionId);
    }

    private static function subscribePath(string $storeName): string
    {
        return '/v1.0/configuration/' . rawurlencode($storeName) . '/subscribe';
    }

    /**
     * A Server-Sent Events stream may come without a content type; Dapr's finite registration is always JSON.
     */
    private static function isFiniteRegistration(ResponseInterface $response): bool
    {
        $mediaType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));

        return $mediaType === 'application/json';
    }

    /**
     * Releases the response, unsubscribes the registration once when its ID is known, and throws the migration path.
     *
     * @throws ConfigurationStreamUnsupported always
     */
    private function rejectFiniteRegistration(string $storeName, ResponseInterface $response): never
    {
        $stream = $response->getBody();
        try {
            $body = $stream->getContents();
        } finally {
            $stream->close();
        }

        try {
            // @mago-expect analysis:mixed-assignment — decoded JSON; the ID is checked below
            $registration = JsonHelper::decode($body);
        } catch (\JsonException) {
            $registration = null;
        }
        $id = self::registrationId($registration);
        $status = $response->getStatusCode();
        if ($id === null) {
            throw new ConfigurationStreamUnsupported($storeName, null, false, $body, registrationStatus: $status);
        }

        try {
            // false when the sidecar answered without an error but did not confirm, such as `{"ok":false}`
            $confirmed = $this->unsubscribe($storeName, $id);
        } catch (\Throwable $failure) {
            throw new ConfigurationStreamUnsupported($storeName, $id, false, $body, $failure, $status);
        }

        throw new ConfigurationStreamUnsupported($storeName, $id, $confirmed, $body, registrationStatus: $status);
    }

    /**
     * @return ?non-empty-string the `id` of the sidecar's `{"id": "..."}` registration answer
     */
    private static function registrationId(mixed $registration): ?string
    {
        if (!is_array($registration) || !is_string($registration['id'] ?? null) || $registration['id'] === '') {
            return null;
        }

        return $registration['id'];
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
