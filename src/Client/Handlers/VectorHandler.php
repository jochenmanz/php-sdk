<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\AlphaQuery;
use Dapr\Client\Internal\AlphaResponse;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Search\IndexWriteResult;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Client\Vector\BatchQueryResult;
use Dapr\Client\Vector\CollectionInfo;
use Dapr\Client\Vector\VectorQueryResult;
use Dapr\Client\Vector\VectorRecord;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/** Dapr 1.19 vector API (alpha1). Query/options arrays use protobuf JSON field names. */
// @mago-expect lint:too-many-methods — each alpha vector operation has blocking and async twins.
class VectorHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /** @param array<string, string> $metadata */
    public function createCollection(
        string $storeName,
        string $collection,
        int $dimensions,
        string $metric = 'DISTANCE_METRIC_UNSPECIFIED',
        array $metadata = [],
    ): void {
        $this->createCollectionAsync($storeName, $collection, $dimensions, $metric, $metadata)->wait(true);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<null> */
    public function createCollectionAsync(
        string $storeName,
        string $collection,
        int $dimensions,
        string $metric = 'DISTANCE_METRIC_UNSPECIFIED',
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/vector/' . rawurlencode($storeName) . '/collections/' . rawurlencode($collection),
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) [
                        'dimensions' => $dimensions,
                        'metric' => $metric,
                        'metadata' => (object) $metadata,
                    ]),
                ],
            ),
            static fn(ResponseInterface $response): null => null,
        );
    }

    /** @param array<string, string> $metadata */
    public function getCollection(string $storeName, string $collection, array $metadata = []): CollectionInfo
    {
        return $this->getCollectionAsync($storeName, $collection, $metadata)->wait(true);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<CollectionInfo> */
    public function getCollectionAsync(string $storeName, string $collection, array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request(
                'GET',
                '/v1.0-alpha1/vector/' . rawurlencode($storeName) . '/collections/' . rawurlencode($collection),
                ['query' => MetadataQuery::from($metadata)],
            ),
            static fn(ResponseInterface $response): CollectionInfo => CollectionInfo::fromArray(AlphaResponse::decode(
                $response,
            )),
        );
    }

    /** @param array<string, string> $metadata
     * @return list<string> */
    public function listCollections(string $storeName, array $metadata = []): array
    {
        return $this->listCollectionsAsync($storeName, $metadata)->wait(true);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<list<string>> */
    public function listCollectionsAsync(string $storeName, array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', '/v1.0-alpha1/vector/' . rawurlencode($storeName) . '/collections', [
                'query' => MetadataQuery::from($metadata),
            ]),
            static fn(ResponseInterface $response): array => array_values(AlphaResponse::strings(
                AlphaResponse::decode($response),
                'collections',
            )),
        );
    }

    /** @param array<string, string> $metadata */
    public function deleteCollection(string $storeName, string $collection, array $metadata = []): void
    {
        $this->deleteCollectionAsync($storeName, $collection, $metadata)->wait(true);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<null> */
    public function deleteCollectionAsync(string $storeName, string $collection, array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request(
                'DELETE',
                '/v1.0-alpha1/vector/' . rawurlencode($storeName) . '/collections/' . rawurlencode($collection),
                ['query' => MetadataQuery::from($metadata)],
            ),
            static fn(ResponseInterface $response): null => null,
        );
    }

    /** @param list<VectorRecord> $records
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata */
    public function upsertVectors(
        string $storeName,
        string $collection,
        array $records,
        ?array $options = null,
        array $metadata = [],
    ): IndexWriteResult {
        return $this->upsertVectorsAsync($storeName, $collection, $records, $options, $metadata)->wait(true);
    }

    /** @param list<VectorRecord> $records
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata
     * @return PromiseInterface<IndexWriteResult> */
    public function upsertVectorsAsync(
        string $storeName,
        string $collection,
        array $records,
        ?array $options = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/vector/'
                . rawurlencode($storeName)
                . '/collections'
                . '/'
                . rawurlencode($collection)
                . '/vectors',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) [
                        'records' => $records,
                        ...($options === null ? [] : ['options' => (object) $options]),
                        'metadata' => (object) $metadata,
                    ]),
                ],
            ),
            static fn(ResponseInterface $response): IndexWriteResult => IndexWriteResult::fromArray(AlphaResponse::decode(
                $response,
            )),
        );
    }

    /** @param list<string> $ids
     * @param array<string, string> $metadata
     * @return list<VectorRecord> */
    public function getVectors(
        string $storeName,
        string $collection,
        array $ids,
        ?bool $includeValues = null,
        array $metadata = [],
    ): array {
        return $this->getVectorsAsync($storeName, $collection, $ids, $includeValues, $metadata)->wait(true);
    }

    /** @param list<string> $ids
     * @param array<string, string> $metadata
     * @return PromiseInterface<list<VectorRecord>> */
    public function getVectorsAsync(
        string $storeName,
        string $collection,
        array $ids,
        ?bool $includeValues = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/vector/'
                . rawurlencode($storeName)
                . '/collections'
                . '/'
                . rawurlencode($collection)
                . '/vectors/get',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) [
                        'ids' => $ids,
                        ...($includeValues === null ? [] : ['includeValues' => $includeValues]),
                        'metadata' => (object) $metadata,
                    ]),
                ],
            ),
            static fn(ResponseInterface $response): array => array_map(
                VectorRecord::fromArray(...),
                AlphaResponse::objects(AlphaResponse::decode($response), 'records'),
            ),
        );
    }

    /** @param list<string> $ids
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata */
    public function deleteVectors(
        string $storeName,
        string $collection,
        array $ids,
        ?array $options = null,
        array $metadata = [],
    ): IndexWriteResult {
        return $this->deleteVectorsAsync($storeName, $collection, $ids, $options, $metadata)->wait(true);
    }

    /** @param list<string> $ids
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata
     * @return PromiseInterface<IndexWriteResult> */
    public function deleteVectorsAsync(
        string $storeName,
        string $collection,
        array $ids,
        ?array $options = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/vector/'
                . rawurlencode($storeName)
                . '/collections'
                . '/'
                . rawurlencode($collection)
                . '/vectors/delete',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) [
                        'ids' => $ids,
                        ...($options === null ? [] : ['options' => (object) $options]),
                        'metadata' => (object) $metadata,
                    ]),
                ],
            ),
            static fn(ResponseInterface $response): IndexWriteResult => IndexWriteResult::fromArray(AlphaResponse::decode(
                $response,
            )),
        );
    }

    /** @param array<array-key, mixed> $query Dapr VectorQuery fields (vector/byId, filter, metric, threshold and projection).
     * @param array<string, string> $metadata */
    public function queryVectors(
        string $storeName,
        string $collection,
        array $query,
        array $metadata = [],
    ): VectorQueryResult {
        return $this->queryVectorsAsync($storeName, $collection, $query, $metadata)->wait(true);
    }

    /** @param array<array-key, mixed> $query Dapr VectorQuery fields (vector/byId, filter, metric, threshold and projection).
     * @param array<string, string> $metadata
     * @return PromiseInterface<VectorQueryResult> */
    public function queryVectorsAsync(
        string $storeName,
        string $collection,
        array $query,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/vector/'
                . rawurlencode($storeName)
                . '/collections'
                . '/'
                . rawurlencode($collection)
                . '/query',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) [
                        'query' => AlphaQuery::json($query),
                        'metadata' => (object) $metadata,
                    ]),
                ],
            ),
            static fn(ResponseInterface $response): VectorQueryResult => VectorQueryResult::fromArray(AlphaResponse::decode(
                $response,
            )),
        );
    }

    /** @param list<array<array-key, mixed>> $queries
     * @param array<string, string> $metadata
     * @return list<BatchQueryResult> */
    public function batchQueryVectors(
        string $storeName,
        string $collection,
        array $queries,
        array $metadata = [],
    ): array {
        return $this->batchQueryVectorsAsync($storeName, $collection, $queries, $metadata)->wait(true);
    }

    /** @param list<array<array-key, mixed>> $queries
     * @param array<string, string> $metadata
     * @return PromiseInterface<list<BatchQueryResult>> */
    public function batchQueryVectorsAsync(
        string $storeName,
        string $collection,
        array $queries,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/vector/'
                . rawurlencode($storeName)
                . '/collections'
                . '/'
                . rawurlencode($collection)
                . '/batch-query',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) [
                        'queries' => array_map(AlphaQuery::json(...), $queries),
                        'metadata' => (object) $metadata,
                    ]),
                ],
            ),
            static fn(ResponseInterface $response): array => array_map(
                BatchQueryResult::fromArray(...),
                AlphaResponse::objects(AlphaResponse::decode($response), 'results'),
            ),
        );
    }
}
