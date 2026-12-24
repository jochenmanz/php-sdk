<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\ConfigurationItem;
use Dapr\Client\ConfigurationSubscription;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Helpers\Internal\MetadataQuery;
use Dapr\Tracing\Internal\TracedCall;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Query;
use Psr\Http\Message\ResponseInterface;

final class ConfigurationHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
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
        $response = Await::response(
            $this->transport,
            'GET',
            '/v1.0/configuration/' . PathSegment::encode($storeName, 'storeName'),
            ['query' => self::query($keys, $metadata)],
        );
        // Sidecar returns 204 with no body when none of the requested keys exist.
        if ($response->getStatusCode() === 204) {
            return [];
        }

        return ConfigurationItem::listFromArray(ResponseJson::decode($response, 'a JSON object'));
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
    public function subscribe(string $storeName, array $keys = [], array $metadata = []): ConfigurationSubscription
    {
        $request = TracedCall::send(
            $this->transport,
            'GET',
            '/v1.0/configuration/' . PathSegment::encode($storeName, 'storeName') . '/subscribe',
            ['query' => self::query($keys, $metadata)],
        );
        try {
            $response = Await::on($request, $this->transport);
        } catch (TaskCancelled $cancelled) {
            throw $this->abandonedRegistration($storeName, $request, $cancelled);
        }

        return self::subscription($storeName, $response);
    }

    /**
     * Handles cancellation when registration may already have succeeded on the sidecar: attempts a single unsubscribe
     * to avoid leaking it, attaching the subscription to {@see TaskCancelled} if cleanup fails. Pending registrations
     * remain unknown, like any aborted request.
     *
     * @param PromiseInterface<ResponseInterface> $request
     */
    private function abandonedRegistration(
        string $storeName,
        PromiseInterface $request,
        TaskCancelled $cancelled,
    ): TaskCancelled {
        if ($request->getState() !== PromiseInterface::FULFILLED) {
            return $cancelled;
        }
        try {
            $subscription = self::subscription($storeName, $request->wait());
        } catch (DaprException) {
            return $cancelled; // without an ID there is nothing to unsubscribe
        }
        try {
            $confirmed = $this->unsubscribe($subscription->storeName, $subscription->id);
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

    private static function subscription(string $storeName, ResponseInterface $response): ConfigurationSubscription
    {
        $body = (string) $response->getBody();
        // @mago-expect analysis:mixed-assignment — decoded JSON; its ID is read next
        $registration = ResponseJson::parse($response, $body, 'a JSON registration');
        // @mago-expect analysis:mixed-assignment — checked right below
        $id = is_array($registration) ? $registration['id'] ?? null : null;
        if (!is_string($id) || $id === '') {
            throw new DaprException(
                "The sidecar answered the configuration subscription of store '{$storeName}' without a "
                . 'subscription ID, so it cannot be unsubscribed',
                $response->getStatusCode(),
                statusCode: $response->getStatusCode(),
                responseBody: $body,
            );
        }

        return new ConfigurationSubscription($storeName, $id);
    }

    /**
     * Cancels a configuration subscription on the sidecar. Never retried automatically: retrying after a lost response
     * reports the subscription as missing, masking whether the first call succeeded.
     *
     * @return bool `true` only when the sidecar returns HTTP 2xx with JSON `{"ok": true}`
     *
     * @throws DaprException when the sidecar returns an error status
     */
    public function unsubscribe(string $storeName, string $subscriptionId): bool
    {
        $response = Await::response(
            $this->transport,
            'GET',
            '/v1.0/configuration/'
            . PathSegment::encode($storeName, 'storeName')
            . '/'
            . PathSegment::encode($subscriptionId, 'subscriptionId')
            . '/unsubscribe',
        );
        try {
            // @mago-expect analysis:mixed-assignment — decoded JSON; only a boolean `ok` of true confirms
            $result = JsonHelper::decode($response->getBody()->getContents());
        } catch (\JsonException) {
            return false; // a 2xx without a readable confirmation does not confirm anything
        }

        return is_array($result) && ($result['ok'] ?? null) === true;
    }

    /**
     * @param array<array-key, string|int|float|bool|null> $keys
     * @param array<array-key, string|int|float|bool|null> $metadata
     */
    private static function query(array $keys, array $metadata): string
    {
        $query = ['key' => array_map(strval(...), array_values($keys))];
        $metadata = array_map(static fn(string|int|float|bool|null $value): string => (string) $value, $metadata);

        return Query::build($query + MetadataQuery::from($metadata), PHP_QUERY_RFC3986);
    }
}
