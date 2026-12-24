<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BulkStateItem;
use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\Internal\AllOrNone;
use Dapr\Client\Handlers\Internal\AlphaRequest;
use Dapr\Client\Handlers\Internal\OutboxEvents;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Client\StateQuery;
use Dapr\Client\StateQueryResponse;
use Dapr\Client\StateQueryResult;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Concurrency\Internal\Await;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\EtagConflict;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Helpers\Internal\MetadataQuery;
use Dapr\Helpers\Internal\MetadataValue;
use Dapr\State\StateItem;
use Dapr\Tracing\Internal\TracedCall;

// @mago-expect lint:cyclomatic-complexity — Dapr state operations form one cohesive building block
// @mago-expect lint:too-many-methods — one method per state operation, and the helpers they share
final class StateHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Reads a key and its ETag for subsequent conditional {@see save()} or {@see delete()} calls.
     * Missing keys return a `StateItem` with a `null` value and no ETag.
     *
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the value; a missing key gives `null`
     * @param array<string, string|int|float|bool> $metadata
     *
     * @return StateItem<($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))>
     *
     * @throws \InvalidArgumentException when the value does not fit `$as`
     */
    public function get(
        string $storeName,
        string $key,
        string $as = 'mixed',
        ?Consistency $consistency = null,
        array $metadata = [],
    ): StateItem {
        $query = MetadataQuery::from($metadata);
        if ($consistency !== null) {
            $query['consistency'] = $consistency->consistency();
            $query['concurrency'] = $consistency->concurrency();
        }
        $response = Await::response($this->transport, 'GET', self::keyPath($storeName, $key), ['query' => $query]);
        // Dapr returns 204 with an empty body for missing keys.
        /** @var mixed $value */
        $value = $response->getStatusCode() === 204 ? null : ResponseJson::value($response, 'a JSON value');
        /** @var mixed $value */
        $value = Hydrator::hydrate($as, $value);
        $etag = $response->getHeader('Etag')[0] ?? '';

        return new StateItem($key, $value, $consistency, $etag === '' ? null : $etag, $metadata);
    }

    /**
     * Reads multiple keys in one request. Inspect each item: `found` is `false` for missing keys, and `error` holds
     * the store's error message for keys that failed to load.
     *
     * @param list<string> $keys
     * @param array<string, string|int|float|bool> $metadata
     *
     * @return array<string, BulkStateItem> items keyed by state key
     */
    public function getBulk(string $storeName, array $keys, int $parallelism = 10, array $metadata = []): array
    {
        self::assertKeys($keys);
        $response = Await::response($this->transport, 'POST', self::storePath($storeName, '/bulk'), [
            'body' => JsonHelper::encode([
                'keys' => $keys,
                'parallelism' => $parallelism,
            ]),
            'query' => MetadataQuery::from($metadata),
        ]);
        /** @var list<array{key: string, data?: mixed, etag?: string|int|null, error?: string|null}> $items */
        $items = ResponseJson::decode(
            $response,
            'a JSON list of state items with keys',
            static fn(array $items): bool => (
                array_is_list($items)
                && ResponseJson::records($items, ['key'], ['etag' => ['string', 'int'], 'error' => ['string']])
            ),
        );
        $results = [];
        foreach ($items as $item) {
            $error = $item['error'] ?? '';
            $results[$item['key']] = new BulkStateItem(
                key: $item['key'],
                value: $item['data'] ?? null,
                etag: self::etag($item),
                found: array_key_exists('data', $item),
                error: $error === '' ? null : $error,
            );
        }

        return $results;
    }

    /**
     * Writes items. Several items are not written atomically; use {@see transaction()} for that.
     *
     * @throws EtagConflict when the sidecar returns `409 Conflict` for a stale ETag (stores using other status codes
     *                      surface as `DaprException`)
     * @throws DaprException when the store rejects the write for another reason
     */
    public function save(string $storeName, StateItem ...$items): void
    {
        self::assertKeys(array_map(static fn(StateItem $item): string => $item->key, $items));
        $this->write(self::storePath($storeName), ['body' => JsonHelper::encode(array_values($items))]);
    }

    /**
     * Deletes keys in parallel; use {@see transaction()} with delete operations for atomicity.
     * A {@see DeleteTransactionRequest} with an ETag deletes conditionally and may override consistency or metadata.
     *
     * @throws EtagConflict when the sidecar returns `409 Conflict` for a stale ETag
     * @throws DaprException for the first delete rejected by the store
     */
    public function delete(string $storeName, DeleteTransactionRequest|string ...$keys): void
    {
        $requests = [];
        foreach ($keys as $key) {
            $delete = is_string($key) ? new DeleteTransactionRequest($key) : $key;
            // Validate every key before sending any request so a bad batch never partially executes.
            $requests[] = [self::keyPath($storeName, $delete->key), self::deleteOptions($delete)];
        }
        $deletes = [];
        try {
            foreach ($requests as [$path, $options]) {
                $deletes[] = TracedCall::send($this->transport, 'DELETE', $path, $options);
            }
        } catch (\Throwable $failure) {
            AllOrNone::cancelAll($deletes);
            throw $failure;
        }
        try {
            Await::on(AllOrNone::settle($deletes), $this->transport);
        } catch (DaprException $failure) {
            throw self::writeFailure($failure);
        }
    }

    /**
     * Runs all operations in one transaction. Events for the outbox
     * ({@see \Dapr\Client\StateTransactionRequest::outboxEvent()}) may be anywhere in the list.
     *
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<string, string|int|float|bool> $metadata
     *
     * @throws \InvalidArgumentException when an outbox event has no upsert of its key, or a key has two events
     * @throws EtagConflict when the sidecar returns `409 Conflict` for a stale ETag
     * @throws DaprException when the store rejects the transaction
     */
    public function transaction(string $storeName, array $operations, array $metadata = []): void
    {
        $operations = OutboxEvents::arrange(array_values($operations));
        self::assertKeys(array_map(
            static fn(DeleteTransactionRequest|UpsertTransactionRequest $operation): string => $operation->key,
            $operations,
        ));
        $body = [
            'operations' => array_map(
                static fn(DeleteTransactionRequest|UpsertTransactionRequest $operation): array => $operation->toArray(),
                $operations,
            ),
        ];
        if ($metadata !== []) {
            $body['metadata'] = MetadataValue::map($metadata);
        }
        $this->write(self::storePath($storeName, '/transaction'), ['body' => JsonHelper::encode($body)]);
    }

    /**
     * Queries the values in a store that supports it (alpha API).
     *
     * @param array<array-key, mixed>|StateQuery $query
     * @param array<string, string|int|float|bool> $metadata
     *
     * @throws DaprException when the store cannot run the query
     */
    public function query(string $storeName, array|StateQuery $query, array $metadata = []): StateQueryResponse
    {
        $response = Await::response($this->transport, 'POST', AlphaRequest::path('state', $storeName, 'query'), [
            'body' => JsonHelper::encode($query),
            'query' => MetadataQuery::from($metadata),
        ]);
        /** @var array{
         *     token?: string|null,
         *     results?: list<array{key?: string|null, data?: mixed, etag?: string|int|null, error?: string|null}>|null,
         * } $data
         */
        $data = ResponseJson::decode(
            $response,
            'a JSON object with a list of results',
            static fn(array $data): bool => (
                ResponseJson::optional($data, ['token' => ['string']])
                && ResponseJson::listOfRecords(
                    $data,
                    'results',
                    [],
                    [
                        'key' => ['string'],
                        'etag' => ['string', 'int'],
                        'error' => ['string'],
                    ],
                )
            ),
        );

        return new StateQueryResponse(
            results: array_map(
                static fn(array $item): StateQueryResult => new StateQueryResult(
                    key: $item['key'] ?? '',
                    value: $item['data'] ?? null,
                    etag: self::etag($item),
                    error: $item['error'] ?? null,
                ),
                $data['results'] ?? [],
            ),
            token: $data['token'] ?? null,
        );
    }

    /**
     * Keys sent in a request body follow the same segment rules as path keys (no empty, `.`, or `..`).
     *
     * @param array<array-key, string> $keys
     *
     * @throws \InvalidArgumentException
     */
    private static function assertKeys(array $keys): void
    {
        foreach ($keys as $key) {
            PathSegment::encode($key, 'key');
        }
    }

    private static function storePath(string $storeName, string $suffix = ''): string
    {
        return '/v1.0/state/' . PathSegment::encode($storeName, 'storeName') . $suffix;
    }

    private static function keyPath(string $storeName, string $key): string
    {
        return self::storePath($storeName, '/' . PathSegment::encode($key, 'key'));
    }

    /**
     * @param array{etag?: string|int|null, ...} $item
     */
    private static function etag(array $item): ?string
    {
        return ($item['etag'] ?? null) === null ? null : (string) $item['etag'];
    }

    /**
     * @return array{query: array<string, mixed>, headers?: array<string, string>}
     *
     * @throws \InvalidArgumentException when the ETag cannot be sent in a header
     */
    private static function deleteOptions(DeleteTransactionRequest $delete): array
    {
        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', (string) $delete->etag) === 1) {
            throw new \InvalidArgumentException("The ETag of key \"{$delete->key}\" is not a valid header value.");
        }
        $consistency = $delete->consistency ?? Consistency::EventualLastWrite;
        $consistency = $delete->etag === null ? $consistency : $consistency->withFirstWrite();
        $options = [
            'query' => [
                'consistency' => $consistency->consistency(),
                'concurrency' => $consistency->concurrency(),
                ...MetadataQuery::from($delete->metadata),
            ],
        ];
        if ($delete->etag !== null) {
            $options['headers'] = ['If-Match' => $delete->etag];
        }

        return $options;
    }

    /**
     * @param array{body: string} $options
     *
     * @throws DaprException
     */
    private function write(string $path, array $options): void
    {
        try {
            Await::response($this->transport, 'POST', $path, $options);
        } catch (DaprException $failure) {
            throw self::writeFailure($failure);
        }
    }

    /**
     * Turns HTTP `409 Conflict` into {@see EtagConflict}.
     */
    private static function writeFailure(DaprException $failure): DaprException
    {
        return $failure->getStatusCode() === 409 ? EtagConflict::from($failure) : $failure;
    }
}
