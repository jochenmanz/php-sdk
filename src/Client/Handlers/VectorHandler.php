<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Handlers\Internal\AlphaRequest;
use Dapr\Client\Handlers\Internal\RequestFields;
use Dapr\Client\Internal\AlphaQuery;
use Dapr\Client\Internal\AlphaResponse;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Client\Search\IndexWriteResult;
use Dapr\Client\Vector\BatchQueryResult;
use Dapr\Client\Vector\CollectionInfo;
use Dapr\Client\Vector\VectorQueryResult;
use Dapr\Client\Vector\VectorRecord;
use Dapr\Concurrency\Internal\Await;
use Dapr\Helpers\Internal\MetadataQuery;

/**
 * Dapr 1.19 vector API (alpha1). Query/options arrays use protobuf JSON field names.
 *
 * @experimental an alpha API of Dapr, which may change in any version
 */
final class VectorHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * @param array<string, string> $metadata
     */
    public function createCollection(
        string $storeName,
        string $collection,
        int $dimensions,
        string $metric = 'DISTANCE_METRIC_UNSPECIFIED',
        array $metadata = [],
    ): void {
        Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('vector', $storeName, 'collections', $collection),
            AlphaRequest::json(['dimensions' => $dimensions, 'metric' => $metric, 'metadata' => (object) $metadata]),
        );
    }

    /**
     * @param array<string, string> $metadata
     */
    public function getCollection(string $storeName, string $collection, array $metadata = []): CollectionInfo
    {
        $response = Await::response(
            $this->transport,
            'GET',
            AlphaRequest::path('vector', $storeName, 'collections', $collection),
            ['query' => MetadataQuery::from($metadata)],
        );

        return AlphaResponse::read($response, CollectionInfo::fromArray(...));
    }

    /**
     * @param array<string, string> $metadata
     *
     * @return list<string>
     */
    public function listCollections(string $storeName, array $metadata = []): array
    {
        $response = Await::response($this->transport, 'GET', AlphaRequest::path('vector', $storeName, 'collections'), [
            'query' => MetadataQuery::from($metadata),
        ]);

        return AlphaResponse::read($response, static fn(array $value): array => AlphaResponse::names(
            $value,
            'collections',
        ));
    }

    /**
     * @param array<string, string> $metadata
     */
    public function deleteCollection(string $storeName, string $collection, array $metadata = []): void
    {
        Await::response(
            $this->transport,
            'DELETE',
            AlphaRequest::path('vector', $storeName, 'collections', $collection),
            ['query' => MetadataQuery::from($metadata)],
        );
    }

    /**
     * @param list<VectorRecord> $records
     * @param array<string, mixed>|null $options
     * @param array<string, string> $metadata
     */
    public function upsertVectors(
        string $storeName,
        string $collection,
        array $records,
        ?array $options = null,
        array $metadata = [],
    ): IndexWriteResult {
        $response = Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('vector', $storeName, 'collections', $collection, 'vectors'),
            AlphaRequest::json([
                'records' => $records,
                ...RequestFields::object('options', $options),
                'metadata' => (object) $metadata,
            ]),
        );

        return AlphaResponse::read($response, IndexWriteResult::fromArray(...));
    }

    /**
     * @param list<string> $ids
     * @param array<string, string> $metadata
     *
     * @return list<VectorRecord>
     */
    public function getVectors(
        string $storeName,
        string $collection,
        array $ids,
        ?bool $includeValues = null,
        array $metadata = [],
    ): array {
        $response = Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('vector', $storeName, 'collections', $collection, 'vectors', 'get'),
            AlphaRequest::json([
                'ids' => $ids,
                ...RequestFields::optional('includeValues', $includeValues),
                'metadata' => (object) $metadata,
            ]),
        );

        return AlphaResponse::read($response, static fn(array $value): array => array_map(
            VectorRecord::fromArray(...),
            AlphaResponse::objects($value, 'records'),
        ));
    }

    /**
     * @param list<string> $ids
     * @param array<string, mixed>|null $options
     * @param array<string, string> $metadata
     */
    public function deleteVectors(
        string $storeName,
        string $collection,
        array $ids,
        ?array $options = null,
        array $metadata = [],
    ): IndexWriteResult {
        $response = Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('vector', $storeName, 'collections', $collection, 'vectors', 'delete'),
            AlphaRequest::json([
                'ids' => $ids,
                ...RequestFields::object('options', $options),
                'metadata' => (object) $metadata,
            ]),
        );

        return AlphaResponse::read($response, IndexWriteResult::fromArray(...));
    }

    /**
     * @param array<string, mixed> $query Dapr VectorQuery fields (vector/byId, filter, metric, threshold and projection).
     * @param array<string, string> $metadata
     */
    public function queryVectors(
        string $storeName,
        string $collection,
        array $query,
        array $metadata = [],
    ): VectorQueryResult {
        $response = Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('vector', $storeName, 'collections', $collection, 'query'),
            AlphaRequest::json(['query' => AlphaQuery::json($query), 'metadata' => (object) $metadata]),
        );

        return AlphaResponse::read($response, VectorQueryResult::fromArray(...));
    }

    /**
     * @param list<array<string, mixed>> $queries
     * @param array<string, string> $metadata
     *
     * @return list<BatchQueryResult>
     */
    public function batchQueryVectors(
        string $storeName,
        string $collection,
        array $queries,
        array $metadata = [],
    ): array {
        $response = Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('vector', $storeName, 'collections', $collection, 'batch-query'),
            AlphaRequest::json([
                'queries' => array_map(AlphaQuery::json(...), $queries),
                'metadata' => (object) $metadata,
            ]),
        );

        return AlphaResponse::read($response, static fn(array $value): array => array_map(
            BatchQueryResult::fromArray(...),
            AlphaResponse::objects($value, 'results'),
        ));
    }
}
