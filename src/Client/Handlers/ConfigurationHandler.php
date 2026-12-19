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

// @mago-expect lint:too-many-methods — a public method and a private request builder per operation, plus the deprecated stream's migration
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
                // The sidecar answers 204 without a body when none of the requested keys exist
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
        $request = $this->registerRequest($storeName, $keys, $metadata);
        try {
            return Await::on($request, $this->transport);
        } catch (TaskCancelled $cancelled) {
            throw $this->abandonedRegistration($request, $cancelled);
        }
    }

    /**
     * The cancellation of a task whose registration may already have been answered: when it was, the sidecar holds a
     * subscription that nobody will ever be told about, so one attempt is made to unsubscribe it. When that fails the
     * subscription travels on the exception. A registration still pending stays unknown, like any call that is aborted.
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

        // An answer that does not confirm the unsubscription leaves the subscription possibly live: it travels too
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
     * $stream)` and blocks until the stream ends or the callback calls `$stream->stop()`, which also unsubscribes on
     * the sidecar. No `$keys` subscribes to every key. This call blocks: run it in a worker process.
     *
     * It reads the stream with blocking I/O, which the scheduler cannot drive: inside `Concurrent::all()` it holds up
     * every task, and a cancellation cannot interrupt it.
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
     * Ends a subscription on the sidecar. {@see SubscribeConfigurationStream::stop()} calls it for you. It is never
     * retried automatically: a repeat after a lost answer reports that the subscription does not exist, which hides
     * whether the first call ended it. When the call fails without a response, treat the outcome as unknown.
     *
     * @return bool true only when the sidecar answers with HTTP 2xx and a JSON boolean ok of true
     *
     * @throws DaprException when the sidecar answers with an error status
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
                // Like every other call: a status the sidecar did not mean as success is an error, not `false`
                if (intdiv($response->getStatusCode(), 100) !== 2) {
                    throw DaprException::fromResponse($response);
                }

                try {
                    // @mago-expect analysis:mixed-assignment — decoded JSON; only a boolean `ok` of true confirms
                    $result = JsonHelper::decode($response->getBody()->getContents());
                } catch (\JsonException) {
                    return false; // a 2xx without a readable confirmation is no confirmation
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
     * A Server-Sent Events stream may come without a content type; Dapr's finite registration is always JSON.
     */
    private static function isFiniteRegistration(ResponseInterface $response): bool
    {
        $mediaType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));

        return $mediaType === 'application/json';
    }

    /**
     * Releases the response, unsubscribes the registration once when its ID is known, and builds the migration error.
     * The unsubscribe is a call of the subscribing task like any other: it suspends that task alone, and a
     * cancellation reaches it.
     */
    private function unsupportedStream(string $storeName, ResponseInterface $response): ConfigurationStreamUnsupported
    {
        ['body' => $body, 'id' => $id] = ConfigurationRegistration::readAndClose($response);
        $status = $response->getStatusCode();
        if ($id === null) {
            return new ConfigurationStreamUnsupported($storeName, null, false, $body, registrationStatus: $status);
        }

        try {
            // false when the sidecar answered without an error but did not confirm, such as `{"ok":false}`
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
