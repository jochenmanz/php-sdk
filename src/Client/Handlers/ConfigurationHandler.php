<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\ConfigurationItem;
use Dapr\Client\ConfigurationSubscription;
use Dapr\Client\Internal\ConfigurationRegistration;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\SubscribeConfigurationStream;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\ConfigurationStreamUnsupported;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Query;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:too-many-methods — public method and request builder per operation, plus deprecated stream migration
class ConfigurationHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Reads configuration items; omitting `$keys` returns every item in the store.
     *
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     * @return array<string, ConfigurationItem> items keyed by name
     */
    public function get(string $storeName, array $keys = [], array $metadata = []): array
    {
        return Await::on($this->getRequest($storeName, $keys, $metadata), $this->transport);
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     * @return PromiseInterface<array<string, ConfigurationItem>>
     */
    private function getRequest(string $storeName, array $keys = [], array $metadata = []): PromiseInterface
    {
        $query = $this->buildQuery($keys, $metadata);
        $storeName = PathSegment::encode($storeName, 'storeName');
        return PromiseHandler::handle(
            $this->transport->request('GET', "/v1.0/configuration/{$storeName}", ['query' => $query]),
            static function (ResponseInterface $response): array {
                // Sidecar returns 204 with no body when none of the requested keys exist.
                if ($response->getStatusCode() === 204) {
                    return [];
                }

                $body = $response->getBody()->getContents();
                // @mago-expect analysis:mixed-assignment — JsonHelper::decode mirrors json_decode's mixed result before validation.
                $configuration = ResponseJson::parse($response, $body, 'a JSON object');
                if (!is_array($configuration)) {
                    throw MalformedResponse::expected('a JSON object', $response, $body);
                }

                return ConfigurationItem::listFromArray($configuration);
            },
        );
    }

    /**
     * Registers a subscription for configuration changes (all keys when `$keys` is empty). The sidecar POSTs updates
     * to `/configuration/{store}/{key}`, served by a mounted {@see \Dapr\AppCallback\ConfigurationReceiver}, so an
     * app channel (`--app-port`) is required.
     *
     * Subscriptions persist until {@see unsubscribe()} is called or the sidecar restarts. Retain the returned ID (or
     * unsubscribe in a `finally` block) to avoid leaked callbacks. Registration is never retried automatically; if a
     * request fails without a response, treat the outcome as unknown.
     *
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     *
     * @throws DaprException when the sidecar rejects the request (e.g., `ERR_APP_CHANNEL_NIL`) or omits the ID
     */
    public function register(string $storeName, array $keys = [], array $metadata = []): ConfigurationSubscription
    {
        $request = $this->registerRequest($storeName, $keys, $metadata);
        try {
            return Await::on($request, $this->transport);
        } catch (TaskCancelled $cancelled) {
            throw $this->abandonedRegistration($request, $cancelled);
        }
    }

    /**
     * Handles cancellation when registration may already have succeeded on the sidecar: attempts a single unsubscribe
     * to avoid leaking it, attaching the subscription to {@see TaskCancelled} if cleanup fails. Pending registrations
     * remain unknown, like any aborted request.
     *
     * @param PromiseInterface<ConfigurationSubscription> $request
     */
    private function abandonedRegistration(PromiseInterface $request, TaskCancelled $cancelled): TaskCancelled
    {
        if ($request->getState() !== PromiseInterface::FULFILLED) {
            return $cancelled;
        }
        $subscription = $request->wait();
        try {
            $confirmed = Await::on(
                $this->unsubscribeRequest($subscription->storeName, $subscription->id),
                $this->transport,
            );
        } catch (DaprException $failure) {
            return new TaskCancelled($subscription, $failure);
        }

        // Unconfirmed unsubscribe may leave the subscription active; surface it on the exception.
        return $confirmed
            ? $cancelled
            : new TaskCancelled(
                $subscription,
                new DaprException(
                    "The sidecar did not confirm unsubscribing '{$subscription->id}' from store '{$subscription->storeName}'",
                ),
            );
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     * @return PromiseInterface<ConfigurationSubscription>
     */
    private function registerRequest(string $storeName, array $keys = [], array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', self::subscribePath($storeName), [
                'query' => $this->buildQuery($keys, $metadata),
            ]),
            static function (ResponseInterface $response) use ($storeName): ConfigurationSubscription {
                $body = (string) $response->getBody();
                // @mago-expect analysis:mixed-assignment — decoded JSON; the ID is checked below
                $registration = ResponseJson::parse($response, $body, 'a JSON registration');
                $id = ConfigurationRegistration::id($registration);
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
     * $stream)` until the stream closes or `$stream->stop()` is called (which also unsubscribes). Omitting `$keys`
     * subscribes to all keys.
     *
     * Uses blocking I/O that the scheduler cannot drive: inside `Concurrent::all()` it blocks all tasks and cannot be
     * cancelled, so run it in a dedicated worker process.
     *
     * Dapr 1.19 does not stream over HTTP—it returns a finite JSON registration and delivers changes via callbacks.
     * This method unsubscribes that registration and throws {@see ConfigurationStreamUnsupported}. Only transports that
     * genuinely stream Server-Sent Events remain supported.
     *
     * @deprecated use {@see register()} with a mounted {@see \Dapr\AppCallback\ConfigurationReceiver}; removed in the
     *             next major version
     *
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     *
     * @throws ConfigurationStreamUnsupported when the sidecar returns a finite JSON registration
     */
    public function subscribe(
        string $storeName,
        callable $callback,
        array $keys = [],
        array $metadata = [],
    ): SubscribeConfigurationStream {
        $response = Await::on($this->subscribeRequest($storeName, $keys, $metadata), $this->transport);
        if (self::isFiniteRegistration($response)) {
            throw $this->unsupportedStream($storeName, $response);
        }

        // @mago-expect analysis:deprecated-class — the deprecated subscribe() returns its own deprecated stream
        $stream = new SubscribeConfigurationStream(
            $response->getBody(),
            $callback(...),
            $this->unsubscriber($storeName),
        );
        $stream->process();

        return $stream;
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     * @return PromiseInterface<ResponseInterface>
     */
    private function subscribeRequest(string $storeName, array $keys, array $metadata): PromiseInterface
    {
        return $this->transport->request('GET', self::subscribePath($storeName), [
            'query' => $this->buildQuery($keys, $metadata),
            'stream' => true,
            'unbounded' => true,
        ]);
    }

    /**
     * Cancels a configuration subscription on the sidecar (called automatically by
     * {@see SubscribeConfigurationStream::stop()}). Never retried automatically: retrying after a lost response
     * reports the subscription as missing, masking whether the first call succeeded.
     *
     * @return bool `true` only when the sidecar returns HTTP 2xx with JSON `{"ok": true}`
     *
     * @throws DaprException when the sidecar returns an error status
     */
    public function unsubscribe(string $storeName, string $subscriptionId): bool
    {
        return Await::on($this->unsubscribeRequest($storeName, $subscriptionId), $this->transport);
    }

    /**
     * @return PromiseInterface<bool>
     */
    private function unsubscribeRequest(string $storeName, string $subscriptionId): PromiseInterface
    {
        $path =
            '/v1.0/configuration/'
            . PathSegment::encode($storeName, 'storeName')
            . '/'
            . PathSegment::encode($subscriptionId, 'subscriptionId')
            . '/unsubscribe';

        return PromiseHandler::handle(
            $this->transport->request('GET', $path),
            static function (ResponseInterface $response): bool {
                if (intdiv($response->getStatusCode(), 100) !== 2) {
                    throw DaprException::fromResponse($response);
                }

                try {
                    // @mago-expect analysis:mixed-assignment — decoded JSON; only a boolean `ok` of true confirms
                    $result = JsonHelper::decode($response->getBody()->getContents());
                } catch (\JsonException) {
                    return false; // a 2xx without a readable confirmation does not confirm anything
                }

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
        return '/v1.0/configuration/' . PathSegment::encode($storeName, 'storeName') . '/subscribe';
    }

    /**
     * SSE streams may omit Content-Type; Dapr's finite registration always sends `application/json`.
     */
    private static function isFiniteRegistration(ResponseInterface $response): bool
    {
        $mediaType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));

        return $mediaType === 'application/json';
    }

    /**
     * Closes the response, attempts a single unsubscribe if an ID is present, and constructs the migration exception.
     * The unsubscribe suspends only the calling task and respects cancellation.
     */
    private function unsupportedStream(string $storeName, ResponseInterface $response): ConfigurationStreamUnsupported
    {
        ['body' => $body, 'id' => $id] = ConfigurationRegistration::readAndClose($response);
        $status = $response->getStatusCode();
        if ($id === null) {
            return new ConfigurationStreamUnsupported($storeName, null, false, $body, registrationStatus: $status);
        }

        try {
            $confirmed = Await::on($this->unsubscribeRequest($storeName, $id), $this->transport);
        } catch (DaprException $failure) {
            return new ConfigurationStreamUnsupported($storeName, $id, false, $body, $failure, $status);
        }

        return new ConfigurationStreamUnsupported($storeName, $id, $confirmed, $body, registrationStatus: $status);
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
