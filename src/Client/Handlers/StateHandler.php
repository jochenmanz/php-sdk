<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BulkStateItem;
use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\Handlers\Internal\AllOrNone;
use Dapr\Client\Handlers\Internal\AlphaRequest;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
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
        $response = Await::on($this->getRequest($storeName, $key, $consistency, $metadata), $this->transport);

        // After the wait, in the calling task: the hydration is the caller's code and may read the task's context
        return self::stateItem($response, $as, $key, $consistency, $metadata);
    }

    /**
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<ResponseInterface>
     */
    private function getRequest(
        string $storeName,
        string $key,
        ?Consistency $consistency,
        array $metadata,
    ): PromiseInterface {
        $options = MetadataQuery::from($metadata);
        if ($consistency !== null) {
            $options['consistency'] = $consistency->consistency();
            $options['concurrency'] = $consistency->concurrency();
        }

        return $this->transport->request('GET', self::keyPath($storeName, $key), ['query' => $options]);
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
        return Await::on($this->getBulkRequest($storeName, $keys, $parallelism, $metadata), $this->transport);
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
        self::assertKeys($keys);

        return PromiseHandler::handle(
            $this->transport->request('POST', self::storePath($storeName, '/bulk'), [
                'body' => JsonHelper::encode([
                    'keys' => $keys,
                    'parallelism' => $parallelism,
                ]),
                'query' => MetadataQuery::from($metadata),
            ]),
            static function (ResponseInterface $response): array {
                $items = ResponseJson::decode(
                    $response,
                    'a JSON list of state items with keys',
                    static fn(array $items): bool => (
                        array_is_list($items)
                        && ResponseJson::records($items, ['key'])
                        // An ETag is text (or a number some stores report); an error is text
                        && array_all(
                            $items,
                            static fn(array $item): bool => (
                                in_array(get_debug_type($item['etag'] ?? null), ['null', 'string', 'int'], true)
                                && in_array(get_debug_type($item['error'] ?? null), ['null', 'string'], true)
                            ),
                        )
                    ),
                );
                /** @var list<array{key: string, data?: mixed, etag?: string|int|null, error?: string}> $items */
                return self::bulkItems($items);
            },
        );
    }

    /**
     * Saves one or several items in one call. An item with an ETag is saved only if the stored ETag still matches
     * (optimistic concurrency).
     *
     * @throws EtagConflict when the sidecar answers `409 Conflict`, which is how it reports a stale ETag on a save. A
     *                      store may report a stale ETag some other way, which then surfaces as a `DaprException`.
     * @throws DaprException when the store rejects the write for another reason
     */
    public function save(string $storeName, StateItem ...$items): void
    {
        Await::on($this->saveRequest($storeName, ...$items), $this->transport);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function saveRequest(string $storeName, StateItem ...$items): PromiseInterface
    {
        self::assertKeys(array_map(static fn(StateItem $item): string => $item->key, $items));

        return $this->writeRequest('POST', self::storePath($storeName), [
            'body' => JsonHelper::encode(array_values($items)),
        ]);
    }

    /**
     * Deletes keys, in parallel; to make them atomic, use {@see transaction()} with delete operations instead. A
     * {@see DeleteTransactionRequest} with an ETag deletes only if the stored ETag still matches, and may set its own
     * consistency and metadata.
     *
     * @throws EtagConflict when the sidecar answers a delete with `409 Conflict` for a stale ETag
     * @throws DaprException for the first delete the store rejects
     */
    public function delete(string $storeName, DeleteTransactionRequest|string ...$keys): void
    {
        Await::on($this->deleteRequests($storeName, ...$keys), $this->transport);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function deleteRequests(string $storeName, DeleteTransactionRequest|string ...$keys): PromiseInterface
    {
        $requests = array_map(static fn(DeleteTransactionRequest|string $key): DeleteTransactionRequest => is_string(
            $key,
        )
                ? new DeleteTransactionRequest($key)
                : $key, array_values($keys));
        $prepared = [];
        foreach ($requests as $request) {
            // Refuse before the first delete is sent: the sidecar never sees half of a batch that cannot be built
            if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $request->etag) === 1) {
                throw new \InvalidArgumentException("The ETag of key \"{$request->key}\" is not a valid header value.");
            }
            $prepared[] = [self::keyPath($storeName, $request->key), $request];
        }
        $deletes = [];
        try {
            foreach ($prepared as [$path, $request]) {
                $deletes[] = $this->deleteRequest($path, $request);
            }
        } catch (\Throwable $failure) {
            AllOrNone::cancelAll($deletes);
            throw $failure;
        }

        return AllOrNone::settle($deletes);
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     */
    public function transaction(string $storeName, array $operations, array $metadata = []): void
    {
        Await::on($this->transactionRequest($storeName, $operations, $metadata), $this->transport);
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<null>
     */
    private function transactionRequest(string $storeName, array $operations, array $metadata = []): PromiseInterface
    {
        self::assertKeys(array_map(
            static fn(DeleteTransactionRequest|UpsertTransactionRequest $operation): string => $operation->key,
            array_values($operations),
        ));
        $body = [
            'operations' => array_map(
                static fn(DeleteTransactionRequest|UpsertTransactionRequest $operation): array => $operation->toArray(),
                array_values($operations),
            ),
        ];
        // An empty PHP array would encode as a JSON list, but Dapr expects an object
        if ($metadata !== []) {
            $body['metadata'] = \Dapr\Helpers\MetadataValue::map($metadata);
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
        return Await::on($this->queryRequest($storeName, $query, $metadata), $this->transport);
    }

    /**
     * @param array<array-key, mixed>|StateQuery $query
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<StateQueryResponse>
     */
    private function queryRequest(string $storeName, array|StateQuery $query, array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('POST', AlphaRequest::path('state', $storeName, 'query'), [
                'body' => JsonHelper::encode($query),
                'query' => MetadataQuery::from($metadata),
            ]),
            static function (ResponseInterface $response): StateQueryResponse {
                $data = ResponseJson::decode(
                    $response,
                    'a JSON object with a list of results',
                    static fn(array $data): bool => (
                        ResponseJson::listOfRecords($data, 'results', [])
                        && in_array(get_debug_type($data['token'] ?? null), ['null', 'string'], true)
                    ),
                );
                /** @var array<string, mixed> $data */
                return self::queryResponse($data);
            },
        );
    }

    /**
     * Keys that travel in a request body follow the same rule as keys in a path: no empty, `.` or `..` key.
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
        $value = $response->getStatusCode() === 204 ? null : ResponseJson::value($response, 'a JSON value');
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
    private function deleteRequest(string $path, DeleteTransactionRequest $delete): PromiseInterface
    {
        $consistency =
            $delete->consistency
            ?? ($delete->etag !== '' ? Consistency::EventualFirstWrite : Consistency::EventualLastWrite);
        // An ETag forces first-write, keeping the requested strength
        if ($delete->etag !== '' && !$consistency->isFirstWrite()) {
            $consistency = $consistency === Consistency::StrongLastWrite
                ? Consistency::StrongFirstWrite
                : Consistency::EventualFirstWrite;
        }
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
        return $this->writeRequest('DELETE', $path, $options);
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
