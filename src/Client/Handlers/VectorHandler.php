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
use Dapr\Concurrency\Await;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/** Dapr 1.19 vector API (alpha1). Query/options arrays use protobuf JSON field names. */
// @mago-expect lint:too-many-methods — each alpha vector operation is a public method and a private request builder.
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
        Await::on(
            $this->createCollectionRequest($storeName, $collection, $dimensions, $metric, $metadata),
            $this->transport,
        );
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<null> */
    private function createCollectionRequest(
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
        return Await::on($this->getCollectionRequest($storeName, $collection, $metadata), $this->transport);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<CollectionInfo> */
    private function getCollectionRequest(string $storeName, string $collection, array $metadata = []): PromiseInterface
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
        return Await::on($this->listCollectionsRequest($storeName, $metadata), $this->transport);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<list<string>> */
    private function listCollectionsRequest(string $storeName, array $metadata = []): PromiseInterface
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
        Await::on($this->deleteCollectionRequest($storeName, $collection, $metadata), $this->transport);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<null> */
    private function deleteCollectionRequest(
        string $storeName,
        string $collection,
        array $metadata = [],
    ): PromiseInterface {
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
        return Await::on(
            $this->upsertVectorsRequest($storeName, $collection, $records, $options, $metadata),
            $this->transport,
        );
    }

    /** @param list<VectorRecord> $records
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata
     * @return PromiseInterface<IndexWriteResult> */
    private function upsertVectorsRequest(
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
        return Await::on(
            $this->getVectorsRequest($storeName, $collection, $ids, $includeValues, $metadata),
            $this->transport,
        );
    }

    /** @param list<string> $ids
     * @param array<string, string> $metadata
     * @return PromiseInterface<list<VectorRecord>> */
    private function getVectorsRequest(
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
        return Await::on(
            $this->deleteVectorsRequest($storeName, $collection, $ids, $options, $metadata),
            $this->transport,
        );
    }

    /** @param list<string> $ids
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata
     * @return PromiseInterface<IndexWriteResult> */
    private function deleteVectorsRequest(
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
        return Await::on($this->queryVectorsRequest($storeName, $collection, $query, $metadata), $this->transport);
    }

    /** @param array<array-key, mixed> $query Dapr VectorQuery fields (vector/byId, filter, metric, threshold and projection).
     * @param array<string, string> $metadata
     * @return PromiseInterface<VectorQueryResult> */
    private function queryVectorsRequest(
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
        return Await::on(
            $this->batchQueryVectorsRequest($storeName, $collection, $queries, $metadata),
            $this->transport,
        );
    }

    /** @param list<array<array-key, mixed>> $queries
     * @param array<string, string> $metadata
     * @return PromiseInterface<list<BatchQueryResult>> */
    private function batchQueryVectorsRequest(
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
