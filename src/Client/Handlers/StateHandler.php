<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\StateQuery;
use Dapr\Client\StateQueryResponse;
use Dapr\Client\StateQueryResult;
use Dapr\Client\DeleteTransactionRequest;
use Dapr\Client\UpsertTransactionRequest;
use Dapr\Consistency\Consistency;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use Dapr\State\StateItem;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:cyclomatic-complexity — Dapr state operations form one cohesive building block
// @mago-expect lint:too-many-methods — expose the complete Dapr state API through this handler
class StateHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    public function getState(
        string $storeName,
        string $key,
        string $asType = 'array',
        ?Consistency $consistency = null,
        array $metadata = [],
    ): mixed {
        return $this->getStateAsync($storeName, $key, $asType, $consistency, $metadata)->wait();
    }

    public function getStateAsync(
        string $storeName,
        string $key,
        string $asType = 'array',
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        return $this->promiseHandler->handle(
            $this->getStateAndEtagAsync($storeName, $key, $asType, $consistency, $metadata),
            static fn(array $result): mixed => $result['value'],
        );
    }

    public function getStateAndEtagAsync(
        string $storeName,
        string $key,
        string $asType = 'array',
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        $options = [];
        if ($metadata !== []) {
            $options = array_merge(...array_map(
                static fn(string|int $key, mixed $value): array => ["metadata.{$key}" => $value],
                array_keys($metadata),
                $metadata,
            ));
        }
        if ($consistency !== null) {
            $options['consistency'] = $consistency->consistency();
            $options['concurrency'] = $consistency->concurrency();
        }
        $storeName = rawurlencode($storeName);
        $key = rawurlencode($key);
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync("/v1.0/state/{$storeName}/{$key}", [
                'query' => $options,
            ]),
            static function (ResponseInterface $response) use ($asType): array {
                // Dapr answers a missing key with 204 and an empty body
                /** @var mixed $value */
                $value = $response->getStatusCode() === 204
                    ? null
                    : JsonHelper::decode($response->getBody()->getContents());
                /** @var mixed $value */
                $value = Hydrator::hydrate($asType, $value);

                return ['value' => $value, 'etag' => $response->getHeader('Etag')[0] ?? ''];
            },
        );
    }

    public function saveState(
        string $storeName,
        string $key,
        mixed $value,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): void {
        $this->saveStateAsync($storeName, $key, $value, $consistency, $metadata)->wait();
    }

    public function saveStateAsync(
        string $storeName,
        string $key,
        mixed $value,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        $item = new StateItem($key, $value, $consistency, null, $metadata);
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/state/{$storeName}", [
            'body' => JsonHelper::encode([$item]),
        ]));
    }

    public function saveBulkState(string $storeName, array $stateItems): bool
    {
        // @mago-expect lint:inline-variable-return — Guzzle promise wait() results are untyped
        /** @var bool $result */
        $result = $this->saveBulkStateAsync($storeName, $stateItems)->wait();
        return $result;
    }

    public function saveBulkStateAsync(string $storeName, array $stateItems): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/state/{$storeName}", [
            'body' => JsonHelper::encode($stateItems),
        ]), static fn(ResponseInterface $response): bool => $response->getStatusCode() >= 200 && $response->getStatusCode() < 300, static fn(\Throwable $ex): bool => false);
    }

    // @mago-expect lint:excessive-parameter-list — Dapr state API contract
    public function trySaveState(
        string $storeName,
        string $key,
        mixed $value,
        string $etag,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): bool {
        // @mago-expect lint:inline-variable-return — Guzzle promise wait() results are untyped
        /** @var bool $result */
        $result = $this->trySaveStateAsync($storeName, $key, $value, $etag, $consistency, $metadata)->wait();
        return $result;
    }

    // @mago-expect lint:excessive-parameter-list — Dapr state API contract
    public function trySaveStateAsync(
        string $storeName,
        string $key,
        mixed $value,
        string $etag,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        $item = new StateItem($key, $value, $consistency ?? Consistency::EventualFirstWrite, $etag, $metadata);
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/state/{$storeName}", [
            'body' => JsonHelper::encode([$item]),
        ]), static fn(ResponseInterface $response): bool => true, static fn(\Throwable $exception): bool => false);
    }

    public function getStateAndEtag(
        string $storeName,
        string $key,
        string $asType = 'array',
        ?Consistency $consistency = null,
        array $metadata = [],
    ): array {
        // @mago-expect lint:inline-variable-return — Guzzle promise wait() results are untyped
        /** @var array{value: mixed, etag: string} $result */
        $result = $this->getStateAndEtagAsync($storeName, $key, $asType, $consistency, $metadata)->wait();
        return $result;
    }

    /**
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     */
    public function executeStateTransaction(string $storeName, array $operations, array $metadata = []): void
    {
        $this->executeStateTransactionAsync($storeName, $operations, $metadata)->wait();
    }

    /**
     * @param string $storeName
     * @param array<array-key, DeleteTransactionRequest|UpsertTransactionRequest> $operations
     * @param array<array-key, mixed> $metadata
     */
    public function executeStateTransactionAsync(
        string $storeName,
        array $operations,
        array $metadata = [],
    ): PromiseInterface {
        $body = [
            'operations' => array_map(static fn(DeleteTransactionRequest|UpsertTransactionRequest $operation): array => [
                'operation' => $operation->operationType,
                'request' => array_merge(
                    [
                        'key' => $operation->key,
                    ],
                    $operation instanceof \Dapr\Client\UpsertTransactionRequest ? ['value' => $operation->value] : [],
                    $operation->etag === '' ? [] : ['etag' => $operation->etag],
                    $operation->metadata === [] ? [] : ['metadata' => $operation->metadata],
                    $operation->consistency === null || $operation->etag === ''
                        ? []
                        : [
                            'options' => [
                                'consistency' => $operation->consistency->consistency(),
                                'concurrency' => $operation->consistency->concurrency(),
                            ],
                        ],
                ),
            ], $operations),
        ];
        // An empty PHP array would encode as a JSON list, but Dapr expects an object
        if ($metadata !== []) {
            $body['metadata'] = $metadata;
        }
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/state/{$storeName}/transaction", [
            'body' => JsonHelper::encode($body),
        ]));
    }

    public function deleteState(
        string $storeName,
        string $key,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): void {
        $this->deleteStateAsync($storeName, $key, $consistency, $metadata)->wait();
    }

    public function deleteStateAsync(
        string $storeName,
        string $key,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        return $this->promiseHandler->handle($this->deleteRequest(
            $storeName,
            $key,
            '',
            $consistency ?? Consistency::EventualLastWrite,
            $metadata,
        ));
    }

    public function tryDeleteStateAsync(
        string $storeName,
        string $key,
        string $etag,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        return $this->promiseHandler->handle(
            $this->deleteRequest($storeName, $key, $etag, $consistency ?? Consistency::EventualFirstWrite, $metadata),
            static fn(ResponseInterface $response): bool => true,
            static fn(\Throwable $error): bool => false,
        );
    }

    /**
     * @param array<array-key, mixed> $metadata
     */
    private function deleteRequest(
        string $storeName,
        string $key,
        string $etag,
        Consistency $consistency,
        array $metadata,
    ): PromiseInterface {
        $query = [
            'consistency' => $consistency->consistency(),
            'concurrency' => $consistency->concurrency(),
        ];
        foreach (array_keys($metadata) as $metadataKey) {
            $query["metadata.{$metadataKey}"] = $metadata[$metadataKey];
        }
        $options = ['query' => $query];
        if ($etag !== '') {
            $options['headers'] = ['If-Match' => $etag];
        }
        $storeName = rawurlencode($storeName);
        $key = rawurlencode($key);
        return $this->httpClient->deleteAsync("/v1.0/state/{$storeName}/{$key}", $options);
    }

    public function tryDeleteState(
        string $storeName,
        string $key,
        string $etag,
        ?Consistency $consistency = null,
        array $metadata = [],
    ): bool {
        // @mago-expect lint:inline-variable-return — Guzzle promise wait() results are untyped
        /** @var bool $result */
        $result = $this->tryDeleteStateAsync($storeName, $key, $etag, $consistency, $metadata)->wait();
        return $result;
    }

    public function getBulkState(string $storeName, array $keys, int $parallelism = 10, array $metadata = []): array
    {
        // @mago-expect lint:inline-variable-return — Guzzle promise wait() results are untyped
        /** @var array<array-key, array{value: mixed, etag: string|null, found: bool}> $result */
        $result = $this->getBulkStateAsync($storeName, $keys, $parallelism, $metadata)->wait();
        return $result;
    }

    public function getBulkStateAsync(
        string $storeName,
        array $keys,
        int $parallelism = 10,
        array $metadata = [],
    ): PromiseInterface {
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync("/v1.0/state/{$storeName}/bulk", [
                'body' => JsonHelper::encode([
                    'keys' => $keys,
                    'parallelism' => $parallelism,
                ]),
                'query' => $metadata !== []
                    ? array_merge(...array_map(
                        static fn(string|int $key, mixed $value): array => ["metadata.{$key}" => $value],
                        array_keys($metadata),
                        $metadata,
                    ))
                    : [],
            ]),
            static function (ResponseInterface $response): array {
                /** @var list<array{key: string, data?: mixed, etag?: string|null}> $items */
                $items = JsonHelper::decode($response->getBody()->getContents());
                return array_merge(...array_map(
                static fn(array $result): array => [
                    $result['key'] => [
                        'value' => $result['data'] ?? null,
                        'etag' => $result['etag'] ?? null,
                        'found' => array_key_exists('data', $result),
                    ],
                ],
                $items,
                ));
            },
        );
    }

    public function query(string $storeName, array $query, array $metadata = []): array
    {
        // @mago-expect lint:inline-variable-return — Guzzle promise wait() results are untyped
        /** @var array<string, mixed> $result */
        $result = $this->queryAsync($storeName, $query, $metadata)->wait(true);
        return $result;
    }

    public function queryAsync(string $storeName, array $query, array $metadata = []): PromiseInterface
    {
        return $this->sendQueryAsync($storeName, $query, $metadata);
    }

    public function queryTyped(string $storeName, array|StateQuery $query, array $metadata = []): StateQueryResponse
    {
        // @mago-expect lint:inline-variable-return — Guzzle promise wait() results are untyped
        /** @var StateQueryResponse $result */
        $result = $this->queryTypedAsync($storeName, $query, $metadata)->wait(true);
        return $result;
    }

    public function queryTypedAsync(string $storeName, array|StateQuery $query, array $metadata = []): PromiseInterface
    {
        return $this->sendQueryAsync($storeName, $query, $metadata)->then($this->parseQueryResponse(...));
    }

    private function sendQueryAsync(string $storeName, array|StateQuery $query, array $metadata): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        $options = ['body' => JsonHelper::encode($query)];
        if ($metadata !== []) {
            $options['query'] = array_merge(...array_map(
                static fn(string|int $key, mixed $value): array => ["metadata.{$key}" => $value],
                array_keys($metadata),
                $metadata,
            ));
        }
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync("/v1.0-alpha1/state/{$storeName}/query", $options),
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
