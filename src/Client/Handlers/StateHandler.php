<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Consistency\Consistency;
use Dapr\Helpers\JsonHelper;
use Dapr\State\StateItem;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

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
        Consistency|null $consistency = null,
        array $metadata = [],
    ): mixed {
        return $this->getStateAsync($storeName, $key, $asType, $consistency, $metadata)->wait();
    }

    public function getStateAsync(
        string $storeName,
        string $key,
        string $asType = 'array',
        Consistency|null $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        return $this->promiseHandler->handle(
            $this->getStateAndEtagAsync($storeName, $key, $asType, $consistency, $metadata),
            fn(array $result): mixed => $result['value'],
        );
    }

    public function getStateAndEtagAsync(
        string $storeName,
        string $key,
        string $asType = 'array',
        null|Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        $options = [];
        if ($metadata !== []) {
            $options = array_merge(...array_map(
                fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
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
            fn(ResponseInterface $response): array => [
                'value' => JsonHelper::decode($response->getBody()->getContents(), $asType),
                'etag' => $response->getHeader('Etag')[0] ?? '',
            ],
        );
    }

    public function saveState(
        string $storeName,
        string $key,
        mixed $value,
        null|Consistency $consistency = null,
        array $metadata = [],
    ): void {
        $this->saveStateAsync($storeName, $key, $value, $consistency, $metadata)->wait();
    }

    public function saveStateAsync(
        string $storeName,
        string $key,
        mixed $value,
        null|Consistency $consistency = null,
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
        return $this->saveBulkStateAsync($storeName, $stateItems)->wait();
    }

    public function saveBulkStateAsync(string $storeName, array $stateItems): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync("/v1.0/state/{$storeName}", ['body' => JsonHelper::encode($stateItems)]),
            fn(ResponseInterface $response): bool => $response->getStatusCode() === 200,
            fn(\Throwable $ex): bool => false,
        );
    }

    // @mago-expect lint:excessive-parameter-list — Dapr state API contract
    public function trySaveState(
        string $storeName,
        string $key,
        mixed $value,
        string $etag,
        null|Consistency $consistency = null,
        array $metadata = [],
    ): bool {
        return $this->trySaveStateAsync($storeName, $key, $value, $etag, $consistency, $metadata)->wait();
    }

    // @mago-expect lint:excessive-parameter-list — Dapr state API contract
    public function trySaveStateAsync(
        string $storeName,
        string $key,
        mixed $value,
        string $etag,
        null|Consistency $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        $item = new StateItem($key, $value, $consistency ?? Consistency::EventualFirstWrite, $etag, $metadata);
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/state/{$storeName}", [
            'body' => JsonHelper::encode([$item]),
        ]), fn(ResponseInterface $response): bool => true, fn(\Throwable $exception): bool => false);
    }

    public function getStateAndEtag(
        string $storeName,
        string $key,
        string $asType = 'array',
        null|Consistency $consistency = null,
        array $metadata = [],
    ): array {
        return $this->getStateAndEtagAsync($storeName, $key, $asType, $consistency, $metadata)->wait();
    }

    public function executeStateTransaction(string $storeName, array $operations, array $metadata = []): void
    {
        $this->executeStateTransactionAsync($storeName, $operations, $metadata)->wait();
    }

    /**
     * @param string $storeName
     * @param \Dapr\Client\StateTransactionRequest[] $operations
     * @param array<array-key, string> $metadata
     * @return PromiseInterface<void>
     */
    public function executeStateTransactionAsync(
        string $storeName,
        array $operations,
        array $metadata = [],
    ): PromiseInterface {
        $options = [
            'body' => JsonHelper::encode([
                'operations' => array_map(fn(object $operation): array => [
                    'operation' => $operation->operationType,
                    'request' => array_merge(
                        [
                            'key' => $operation->key,
                        ],
                        $operation instanceof \Dapr\Client\UpsertTransactionRequest ? ['value' => $operation->value] : [],
                        $operation->etag === null || $operation->etag === '' ? [] : ['etag' => $operation->etag],
                        $operation->metadata === [] ? [] : ['metadata' => $operation->metadata],
                        $operation->consistency === null || ($operation->etag === null || $operation->etag === '')
                            ? []
                            : [
                                'options' => [
                                    'consistency' => $operation->consistency->consistency(),
                                    'concurrency' => $operation->consistency->concurrency(),
                                ],
                            ],
                    ),
                ], $operations),
                'metadata' => $metadata,
            ]),
        ];
        $storeName = rawurlencode($storeName);
        return $this->promiseHandler->handle($this->httpClient->postAsync("/v1.0/state/{$storeName}/transaction", $options));
    }

    public function deleteState(
        string $storeName,
        string $key,
        Consistency|null $consistency = null,
        array $metadata = [],
    ): void {
        $this->deleteStateAsync($storeName, $key, $consistency, $metadata)->wait();
    }

    public function deleteStateAsync(
        string $storeName,
        string $key,
        Consistency|null $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        return $this->tryDeleteStateAsync($storeName, $key, null, $consistency ?? Consistency::EventualLastWrite, $metadata);
    }

    public function tryDeleteStateAsync(
        string $storeName,
        string $key,
        string $etag,
        Consistency|null $consistency = null,
        array $metadata = [],
    ): PromiseInterface {
        $consistency ??= Consistency::EventualFirstWrite;
        $storeName = rawurlencode($storeName);
        $key = rawurlencode($key);
        return $this->promiseHandler->handle(
            $this->httpClient->deleteAsync(
                "/v1.0/state/{$storeName}/{$key}",
                array_merge(
                    [
                        'query' => $consistency === null
                            ? []
                            : [
                                'consistency' => $consistency->consistency(),
                                'concurrency' => $consistency->concurrency(),
                            ],
                    ],
                    $etag === ''
                        ? []
                        : [
                            'headers' => [
                                'If-Match' => $etag,
                            ],
                        ],
                ),
            ),
            fn(ResponseInterface $response): bool => true,
            fn(\Throwable $error): bool => false,
        );
    }

    public function tryDeleteState(
        string $storeName,
        string $key,
        string $etag,
        Consistency|null $consistency = null,
        array $metadata = [],
    ): bool {
        return $this->tryDeleteStateAsync($storeName, $key, $etag, $consistency, $metadata)->wait();
    }

    public function getBulkState(string $storeName, array $keys, int $parallelism = 10, array $metadata = []): array
    {
        return $this->getBulkStateAsync($storeName, $keys, $parallelism, $metadata)->wait();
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
                'query' => $metadata !== [] ? array_merge(...array_map(
                    fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                    array_keys($metadata),
                    $metadata,
                )) : [],
            ]),
            fn(ResponseInterface $response): array => array_merge(...array_map(
                fn(array $result): array => [
                    $result['key'] => [
                        'value' => $result['data'] ?? null,
                        'etag' => $result['etag'] ?? null,
                    ],
                ],
                JsonHelper::decode($response->getBody()->getContents()),
            )),
        );
    }

    public function query(string $storeName, array $query, array $metadata = []): array
    {
        return $this->queryAsync($storeName, $query, $metadata)->wait(true);
    }

    public function queryAsync(string $storeName, array $query, array $metadata = []): PromiseInterface
    {
        $storeName = rawurlencode($storeName);
        $options = ['body' => JsonHelper::encode($query)];
        if ($metadata !== []) {
            $options['query'] = array_merge(...array_map(
                fn(string $key, mixed $value): array => ["metadata.{$key}" => $value],
                array_keys($metadata),
                $metadata,
            ));
        }
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync("/v1.0-alpha1/state/{$storeName}/query", $options),
            fn(ResponseInterface $response): array => JsonHelper::decode($response->getBody()->getContents()),
        );
    }
}
