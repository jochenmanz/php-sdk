<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BulkStateItem;
use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\StateQuery;
use Dapr\Client\StateQueryResponse;
use Dapr\Client\StateQueryResult;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Concurrency\Await;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\EtagConflict;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use Dapr\State\StateItem;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:cyclomatic-complexity — Dapr state operations form one cohesive building block
// @mago-expect lint:too-many-methods — expose the complete Dapr state API through this handler
class StateHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Reads a key with its ETag, for a later conditional {@see save()} or {@see delete()}. A missing key has a null
     * value and no ETag.
     *
     * @param string $as a class name, or a raw type: `array`, `mixed`, `string`, `int`, `float`, `bool`
     * @param array<array-key, mixed> $metadata
     */
    public function get(
        string $storeName,
        string $key,
        string $as = 'array',
        ?Consistency $consistency = null,
        array $metadata = [],
    ): StateItem {
        return Await::on($this->getRequest($storeName, $key, $as, $consistency, $metadata));
    }

    /**
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<StateItem>
     */
    private function getRequest(
        string $storeName,
        string $key,
        string $as = 'array',
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        $options = MetadataQuery::from($metadata);
        if ($consistency !== null) {
            $options['consistency'] = $consistency->consistency();
            $options['concurrency'] = $consistency->concurrency();
        }
        return PromiseHandler::handle(
            $this->transport->request('GET', self::keyPath($storeName, $key), ['query' => $options]),
            static fn(ResponseInterface $response): StateItem => self::stateItem(
                $response,
                $as,
                $key,
                $consistency,
                $metadata,
            ),
        );
    }

    /**
     * Reads several keys in one call. Check each item: `found` is false for a key without a value, and `error` holds
     * the store's message for a key it failed to read.
     *
     * @param list<string> $keys
     * @param array<array-key, mixed> $metadata
     *
     * @return array<string, BulkStateItem> the items by key
     */
    public function getBulk(string $storeName, array $keys, int $parallelism = 10, array $metadata = []): array
    {
        return Await::on($this->getBulkRequest($storeName, $keys, $parallelism, $metadata));
    }

    /**
     * @param list<string> $keys
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<array<string, BulkStateItem>>
     */
    private function getBulkRequest(
        string $storeName,
        array $keys,
        int $parallelism = 10,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request('POST', self::storePath($storeName, '/bulk'), [
                'body' => JsonHelper::encode([
                    'keys' => $keys,
                    'parallelism' => $parallelism,
                ]),
                'query' => MetadataQuery::from($metadata),
            ]),
            static function (ResponseInterface $response): array {
                /** @var list<array{key: string, data?: mixed, etag?: string|int|null, error?: string}> $items */
                $items = JsonHelper::decode($response->getBody()->getContents());
                return self::bulkItems($items);
            },
        );
    }

    /**
     * Saves one or several items in one call. An item with an ETag is saved only if the stored ETag still matches
     * (optimistic concurrency).
     *
     * @throws EtagConflict when an item's ETag no longer matches the stored one
     * @throws DaprException when the store rejects the write for another reason
     */
    public function save(string $storeName, StateItem ...$items): void
    {
        Await::on($this->saveRequest($storeName, ...$items));
    }

    /**
     * @return PromiseInterface<null>
     */
    private function saveRequest(string $storeName, StateItem ...$items): PromiseInterface
    {
        return $this->writeRequest('POST', self::storePath($storeName), [
            'body' => JsonHelper::encode($items),
        ]);
    }

    /**
     * Deletes keys, in parallel; to make them atomic, use {@see transaction()} with delete operations instead. A
     * {@see DeleteTransactionRequest} with an ETag deletes only if the stored ETag still matches, and may set its own
     * consistency and metadata.
     *
     * @throws EtagConflict when an ETag no longer matches the stored one
     * @throws DaprException for the first delete the store rejects
     */
    public function delete(string $storeName, DeleteTransactionRequest|string ...$keys): void
    {
        Await::on($this->deleteRequests($storeName, ...$keys));
    }

    /**
     * @return PromiseInterface<null>
     */
    private function deleteRequests(string $storeName, DeleteTransactionRequest|string ...$keys): PromiseInterface
    {
        $deletes = [];
        foreach ($keys as $key) {
            $deletes[] = $this->deleteRequest($storeName, is_string($key) ? new DeleteTransactionRequest($key) : $key);
        }

        return Utils::all($deletes)->then(static fn(): null => null);
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     */
    public function transaction(string $storeName, array $operations, array $metadata = []): void
    {
        Await::on($this->transactionRequest($storeName, $operations, $metadata));
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<null>
     */
    private function transactionRequest(string $storeName, array $operations, array $metadata = []): PromiseInterface
    {
        $body = [
            'operations' => array_map(
                static fn(DeleteTransactionRequest|UpsertTransactionRequest $operation): array => $operation->toArray(),
                array_values($operations),
            ),
        ];
        // An empty PHP array would encode as a JSON list, but Dapr expects an object
        if ($metadata !== []) {
            $body['metadata'] = $metadata;
        }
        return $this->writeRequest('POST', self::storePath($storeName, '/transaction'), [
            'body' => JsonHelper::encode($body),
        ]);
    }

    /**
     * Queries a state store (Dapr alpha API) with a {@see StateQuery} (filter, sort, page) or the raw query array.
     *
     * @param array<array-key, mixed>|StateQuery $query
     * @param array<array-key, mixed> $metadata
     */
    public function query(string $storeName, array|StateQuery $query, array $metadata = []): StateQueryResponse
    {
        return Await::on($this->queryRequest($storeName, $query, $metadata));
    }

    /**
     * @param array<array-key, mixed>|StateQuery $query
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<StateQueryResponse>
     */
    private function queryRequest(string $storeName, array|StateQuery $query, array $metadata = []): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        return PromiseHandler::handle(
            $this->transport->request('POST', "/v1.0-alpha1/state/{$storeName}/query", [
                'body' => JsonHelper::encode($query),
                'query' => MetadataQuery::from($metadata),
            ]),
            static function (ResponseInterface $response): StateQueryResponse {
                /** @var array<string, mixed> $data */
                $data = JsonHelper::decode($response->getBody()->getContents());
                return self::queryResponse($data);
            },
        );
    }

    private static function storePath(string $storeName, string $suffix = ''): string
    {
        return '/v1.0/state/' . rawurlencode($storeName) . $suffix;
    }

    private static function keyPath(string $storeName, string $key): string
    {
        return self::storePath($storeName, '/' . rawurlencode($key));
    }

    /**
     * @param array<array-key, mixed> $metadata
     */
    private static function stateItem(
        ResponseInterface $response,
        string $as,
        string $key,
        ?Consistency $consistency,
        array $metadata,
    ): StateItem {
        // Dapr answers a missing key with 204 and an empty body
        /** @var mixed $value */
        $value = $response->getStatusCode() === 204 ? null : JsonHelper::decode($response->getBody()->getContents());
        /** @var mixed $value */
        $value = Hydrator::hydrate($as, $value);

        $etag = $response->getHeader('Etag')[0] ?? '';

        return new StateItem($key, $value, $consistency, $etag === '' ? null : $etag, $metadata);
    }

    /**
     * @param list<array{key: string, data?: mixed, etag?: string|int|null, error?: string}> $items
     *
     * @return array<string, BulkStateItem> the items by key
     */
    private static function bulkItems(array $items): array
    {
        $results = [];
        foreach ($items as $result) {
            $error = $result['error'] ?? '';
            $results[$result['key']] = new BulkStateItem(
                key: $result['key'],
                value: $result['data'] ?? null,
                etag: array_key_exists('etag', $result) && $result['etag'] !== null ? (string) $result['etag'] : null,
                found: array_key_exists('data', $result),
                error: $error === '' ? null : $error,
            );
        }
        return $results;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function queryResponse(array $data): StateQueryResponse
    {
        /** @var list<array{key?: string, data?: mixed, etag?: string|null, error?: string|null}> $items */
        $items = $data['results'] ?? [];
        $results = array_map(
            static fn(array $item): StateQueryResult => new StateQueryResult(
                key: $item['key'] ?? '',
                data: $item['data'] ?? null,
                etag: $item['etag'] ?? null,
                error: $item['error'] ?? null,
            ),
            $items,
        );
        /** @var string|null $token */
        $token = $data['token'] ?? null;
        return new StateQueryResponse(results: $results, token: $token);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function deleteRequest(string $storeName, DeleteTransactionRequest $delete): PromiseInterface
    {
        $consistency =
            $delete->consistency
            ?? ($delete->etag !== '' ? Consistency::EventualFirstWrite : Consistency::EventualLastWrite);
        $options = [
            'query' => [
                'consistency' => $consistency->consistency(),
                'concurrency' => $consistency->concurrency(),
                ...MetadataQuery::from($delete->metadata),
            ],
        ];
        if ($delete->etag !== '') {
            $options['headers'] = ['If-Match' => $delete->etag];
        }
        return $this->writeRequest('DELETE', self::keyPath($storeName, $delete->key), $options);
    }

    /**
     * Sends a write; the sidecar's ETag mismatch (`409 Conflict`) becomes {@see EtagConflict}.
     *
     * @param array{body?: string, query?: array, headers?: array} $options
     *
     * @return PromiseInterface<null>
     */
    private function writeRequest(string $method, string $path, array $options): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request($method, $path, $options),
            static function (ResponseInterface $response): null {
                if (intdiv($response->getStatusCode(), 100) !== 2) {
                    throw DaprException::fromResponse($response);
                }
                return null;
            },
            static function (\Throwable $failure): never {
                throw $failure instanceof DaprException && $failure->getStatusCode() === 409
                    ? EtagConflict::from($failure)
                    : $failure;
            },
        );
    }
}
