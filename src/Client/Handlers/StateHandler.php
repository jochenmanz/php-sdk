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
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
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
     * Reads a key's value, hydrated into `$as` (decoded JSON by default); null when the key does not exist.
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
    ): mixed {
        return $this->getAsync($storeName, $key, $as, $consistency, $metadata)->wait();
    }

    /**
     * @return PromiseInterface<mixed>
     */
    public function getAsync(
        string $storeName,
        string $key,
        string $as = 'array',
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->getWithEtagAsync($storeName, $key, $as, $consistency, $metadata),
            static fn(StateItem $item): mixed => $item->value,
        );
    }

    /**
     * @return PromiseInterface<StateItem>
     */
    public function getWithEtagAsync(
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
        $path = '/v1.0/state/' . rawurlencode($storeName) . '/' . rawurlencode($key);
        return PromiseHandler::handle(
            $this->transport->request('GET', $path, [
                'query' => $options,
            ]),
            static function (ResponseInterface $response) use ($as, $key, $consistency, $metadata): StateItem {
                // Dapr answers a missing key with 204 and an empty body
                /** @var mixed $value */
                $value = $response->getStatusCode() === 204
                    ? null
                    : JsonHelper::decode($response->getBody()->getContents());
                /** @var mixed $value */
                $value = Hydrator::hydrate($as, $value);

                $etag = $response->getHeader('Etag')[0] ?? '';

                return new StateItem($key, $value, $consistency, $etag === '' ? null : $etag, $metadata);
            },
        );
    }

    public function save(
        string $storeName,
        string $key,
        mixed $value,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): void {
        $this->saveAsync($storeName, $key, $value, $consistency, $metadata)->wait();
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function saveAsync(
        string $storeName,
        string $key,
        mixed $value,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        $item = new StateItem($key, $value, $consistency, null, $metadata);
        $storeName = rawurlencode($storeName);
        return $this->writeRequest('POST', "/v1.0/state/{$storeName}", [
            'body' => JsonHelper::encode([$item]),
        ]);
    }

    /**
     * Saves several items in one call.
     *
     * @param list<StateItem> $stateItems
     *
     * @throws \Dapr\Exceptions\DaprException when the store rejects the write, for example on an ETag mismatch
     */
    public function saveBulk(string $storeName, array $stateItems): void
    {
        $this->saveBulkAsync($storeName, $stateItems)->wait();
    }

    /**
     * @return PromiseInterface<null>
     */
    public function saveBulkAsync(string $storeName, array $stateItems): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        return PromiseHandler::handle($this->writeRequest('POST', "/v1.0/state/{$storeName}", [
            'body' => JsonHelper::encode($stateItems),
        ]), static fn(ResponseInterface $response): null => null);
    }

    // @mago-expect lint:excessive-parameter-list — Dapr state API contract
    /**
     * Saves `$value` only if the stored ETag still is `$etag` (optimistic concurrency).
     * An empty ETag uses the supplied options or the eventual last-write default.
     *
     * @return bool false when the ETag no longer matches; any other failure throws
     *
     * @throws \Dapr\Exceptions\DaprException when the write fails for another reason
     */
    public function trySave(
        string $storeName,
        string $key,
        mixed $value,
        string $etag,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): bool {
        // @mago-expect lint:inline-variable-return — Guzzle promise wait() results are untyped
        $result = $this->trySaveAsync($storeName, $key, $value, $etag, $consistency, $metadata)->wait();
        return $result;
    }

    // @mago-expect lint:excessive-parameter-list — Dapr state API contract
    /**
     * @return PromiseInterface<bool>
     */
    public function trySaveAsync(
        string $storeName,
        string $key,
        mixed $value,
        string $etag,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        $item = new StateItem($key, $value, $consistency ?? Consistency::EventualLastWrite, $etag, $metadata);
        $storeName = rawurlencode($storeName);
        return PromiseHandler::handle($this->writeRequest('POST', "/v1.0/state/{$storeName}", [
            'body' => JsonHelper::encode([$item]),
        ]), static fn(ResponseInterface $response): bool => true, self::etagConflict(...));
    }

    /**
     * Reads a key with its ETag, for a later {@see trySave()} or {@see tryDelete()}. A missing key has a null
     * value and no ETag.
     *
     * @param array<array-key, mixed> $metadata
     */
    public function getWithEtag(
        string $storeName,
        string $key,
        string $as = 'array',
        ?Consistency $consistency = null,
        array $metadata = [],
    ): StateItem {
        return $this->getWithEtagAsync($storeName, $key, $as, $consistency, $metadata)->wait();
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     */
    public function transaction(string $storeName, array $operations, array $metadata = []): void
    {
        $this->transactionAsync($storeName, $operations, $metadata)->wait();
    }

    /**
     * @param string $storeName
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function transactionAsync(string $storeName, array $operations, array $metadata = []): PromiseInterface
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
        $storeName = rawurlencode($storeName);
        return $this->writeRequest('POST', "/v1.0/state/{$storeName}/transaction", [
            'body' => JsonHelper::encode($body),
        ]);
    }

    public function delete(string $storeName, string $key, ?Consistency $consistency = null, array $metadata = []): void
    {
        $this->deleteAsync($storeName, $key, $consistency, $metadata)->wait();
    }

    /**
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function deleteAsync(
        string $storeName,
        string $key,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle($this->deleteRequest(
            $storeName,
            $key,
            '',
            $consistency ?? Consistency::EventualLastWrite,
            $metadata,
        ));
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function tryDeleteAsync(
        string $storeName,
        string $key,
        string $etag,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->deleteRequest($storeName, $key, $etag, $consistency ?? Consistency::EventualFirstWrite, $metadata),
            static fn(ResponseInterface $response): bool => true,
            self::etagConflict(...),
        );
    }

    /**
     * Turns the sidecar's ETag mismatch (`409 Conflict`) into `false`; every other failure propagates.
     */
    private static function etagConflict(\Throwable $exception): bool
    {
        if ($exception instanceof DaprException && $exception->getStatusCode() === 409) {
            return false;
        }

        throw $exception;
    }

    /**
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    private function deleteRequest(
        string $storeName,
        string $key,
        string $etag,
        Consistency $consistency,
        array $metadata,
    ): PromiseInterface {
        $options = [
            'query' => [
                'consistency' => $consistency->consistency(),
                'concurrency' => $consistency->concurrency(),
                ...MetadataQuery::from($metadata),
            ],
        ];
        if ($etag !== '') {
            $options['headers'] = ['If-Match' => $etag];
        }
        $storeName = rawurlencode($storeName);
        $key = rawurlencode($key);
        return $this->writeRequest('DELETE', "/v1.0/state/{$storeName}/{$key}", $options);
    }

    /**
     * @param array{body?: string, query?: array, headers?: array} $options
     * @return PromiseInterface<ResponseInterface>
     */
    private function writeRequest(string $method, string $path, array $options): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request($method, $path, $options),
            static fn(ResponseInterface $response): ResponseInterface => intdiv($response->getStatusCode(), 100) === 2
                ? $response
                : throw DaprException::fromResponse($response),
        );
    }

    /**
     * Deletes `$key` only if the stored ETag still is `$etag` (optimistic concurrency); an empty `$etag` deletes
     * unconditionally.
     *
     * @return bool false when the ETag no longer matches; any other failure throws
     *
     * @throws \Dapr\Exceptions\DaprException when the delete fails for another reason
     */
    public function tryDelete(
        string $storeName,
        string $key,
        string $etag,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): bool {
        // @mago-expect lint:inline-variable-return — Guzzle promise wait() results are untyped
        $result = $this->tryDeleteAsync($storeName, $key, $etag, $consistency, $metadata)->wait();
        return $result;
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
        return $this->getBulkAsync($storeName, $keys, $parallelism, $metadata)->wait();
    }

    /**
     * @param list<string> $keys
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<array<string, BulkStateItem>>
     */
    public function getBulkAsync(
        string $storeName,
        array $keys,
        int $parallelism = 10,
        array $metadata = [],
    ): PromiseInterface {
        $storeName = rawurlencode($storeName);
        return PromiseHandler::handle(
            $this->transport->request('POST', "/v1.0/state/{$storeName}/bulk", [
                'body' => JsonHelper::encode([
                    'keys' => $keys,
                    'parallelism' => $parallelism,
                ]),
                'query' => MetadataQuery::from($metadata),
            ]),
            static function (ResponseInterface $response): array {
                /** @var list<array{key: string, data?: mixed, etag?: string|int|null, error?: string}> $items */
                $items = JsonHelper::decode($response->getBody()->getContents());
                $results = [];
                foreach ($items as $result) {
                    $error = $result['error'] ?? '';
                    $results[$result['key']] = new BulkStateItem(
                        key: $result['key'],
                        value: $result['data'] ?? null,
                        etag: array_key_exists('etag', $result) && $result['etag'] !== null
                            ? (string) $result['etag']
                            : null,
                        found: array_key_exists('data', $result),
                        error: $error === '' ? null : $error,
                    );
                }
                return $results;
            },
        );
    }

    /**
     * Deletes several keys, like the JS SDK's `state.deleteBulk()`. The deletes run in parallel; to make them atomic,
     * use {@see transaction()} with delete operations instead.
     *
     * @param list<string|DeleteTransactionRequest> $keys plain keys or explicit delete requests
     * @param array<array-key, mixed> $metadata
     *
     * @throws \Dapr\Exceptions\DaprException for the first delete the store rejects
     * @throws \InvalidArgumentException when the input is not a list of keys and delete requests
     */
    public function deleteBulk(
        string $storeName,
        array $keys,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): void {
        $this->deleteBulkAsync($storeName, $keys, $consistency, $metadata)->wait();
    }

    /**
     * @param list<string|DeleteTransactionRequest> $keys per-item consistency and metadata override batch defaults
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<null>
     * @throws \InvalidArgumentException when the input is not a list of keys and delete requests
     */
    public function deleteBulkAsync(
        string $storeName,
        array $keys,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        self::validateBulkDeleteKeys($keys);
        $deletes = [];
        foreach ($keys as $item) {
            $delete = is_string($item) ? new DeleteTransactionRequest($item) : $item;
            $deletes[] = PromiseHandler::handle($this->deleteRequest(
                $storeName,
                $delete->key,
                $delete->etag,
                $delete->consistency ?? $consistency ?? Consistency::EventualLastWrite,
                array_replace($metadata, $delete->metadata),
            ));
        }

        return Utils::all($deletes)->then(static fn(): null => null);
    }

    /** @param array<array-key, mixed> $keys */
    private static function validateBulkDeleteKeys(array $keys): void
    {
        if (!array_is_list($keys) || !array_all(
            $keys,
            static fn(mixed $item): bool => is_string($item) || $item instanceof DeleteTransactionRequest,
        )) {
            throw new \InvalidArgumentException(
                'Bulk delete requires a list of string keys or DeleteTransactionRequest objects.',
            );
        }
    }

    /**
     * Runs a state query and returns the sidecar's decoded response as is; prefer {@see query()}, which returns typed
     * results.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    public function queryRaw(string $storeName, array $query, array $metadata = []): array
    {
        return $this->queryRawAsync($storeName, $query, $metadata)->wait(true);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function queryRawAsync(string $storeName, array $query, array $metadata = []): PromiseInterface
    {
        return $this->sendQueryAsync($storeName, $query, $metadata);
    }

    /**
     * Queries a state store (Dapr alpha API) with a {@see StateQuery} (filter, sort, page) or the raw query array.
     *
     * @param array<array-key, mixed>|StateQuery $query
     * @param array<array-key, mixed> $metadata
     */
    public function query(string $storeName, array|StateQuery $query, array $metadata = []): StateQueryResponse
    {
        return $this->queryAsync($storeName, $query, $metadata)->wait(true);
    }

    /**
     * @return PromiseInterface<\Dapr\Client\StateQueryResponse>
     */
    public function queryAsync(string $storeName, array|StateQuery $query, array $metadata = []): PromiseInterface
    {
        return $this->sendQueryAsync($storeName, $query, $metadata)->then($this->parseQueryResponse(...));
    }

    /**
     * @return PromiseInterface<array<string, mixed>, mixed>
     */
    private function sendQueryAsync(string $storeName, array|StateQuery $query, array $metadata): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        $options = [
            'body' => JsonHelper::encode($query),
            'query' => MetadataQuery::from($metadata),
        ];
        return PromiseHandler::handle(
            $this->transport->request('POST', "/v1.0-alpha1/state/{$storeName}/query", $options),
            static function (ResponseInterface $response): array {
                // @mago-expect lint:inline-variable-return — JsonHelper::decode() returns mixed
                /** @var array<string, mixed> $data */
                $data = JsonHelper::decode($response->getBody()->getContents());
                return $data;
            },
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function parseQueryResponse(array $data): StateQueryResponse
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
}
