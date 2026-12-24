<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Handlers\Internal\AlphaRequest;
use Dapr\Client\Handlers\Internal\RequestFields;
use Dapr\Client\Internal\AlphaQuery;
use Dapr\Client\Internal\AlphaResponse;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Client\Search\IndexInfo;
use Dapr\Client\Search\IndexWriteResult;
use Dapr\Client\Search\SearchDocument;
use Dapr\Client\Search\SearchResult;
use Dapr\Concurrency\Internal\Await;
use Dapr\Helpers\Internal\MetadataQuery;

/**
 * Dapr 1.19 search API (alpha1). Query/options arrays use protobuf JSON field names.
 *
 * @experimental an alpha API of Dapr, which may change in any version
 */
final class SearchHandler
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
    public function createIndex(string $storeName, string $index, array $metadata = []): void
    {
        Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('search', $storeName, 'indexes', $index),
            AlphaRequest::json($metadata === [] ? [] : ['metadata' => (object) $metadata]),
        );
    }

    /**
     * @param array<string, string> $metadata
     */
    public function getIndex(string $storeName, string $index, array $metadata = []): IndexInfo
    {
        $response = Await::response(
            $this->transport,
            'GET',
            AlphaRequest::path('search', $storeName, 'indexes', $index),
            ['query' => MetadataQuery::from($metadata)],
        );

        return IndexInfo::fromArray(ResponseJson::decode($response, 'a JSON object'));
    }

    /**
     * @param array<string, string> $metadata
     *
     * @return list<string>
     */
    public function listIndexes(string $storeName, array $metadata = []): array
    {
        $response = Await::response($this->transport, 'GET', AlphaRequest::path('search', $storeName, 'indexes'), [
            'query' => MetadataQuery::from($metadata),
        ]);

        return array_values(AlphaResponse::strings(ResponseJson::decode($response, 'a JSON object'), 'indexes'));
    }

    /**
     * @param array<string, string> $metadata
     */
    public function deleteIndex(string $storeName, string $index, array $metadata = []): void
    {
        Await::response($this->transport, 'DELETE', AlphaRequest::path('search', $storeName, 'indexes', $index), [
            'query' => MetadataQuery::from($metadata),
        ]);
    }

    /**
     * @param list<SearchDocument> $documents
     * @param array<string, mixed>|null $options
     * @param array<string, string> $metadata
     */
    public function indexDocuments(
        string $storeName,
        string $index,
        array $documents,
        ?array $options = null,
        array $metadata = [],
    ): IndexWriteResult {
        $response = Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('search', $storeName, 'indexes', $index, 'documents'),
            AlphaRequest::json([
                'documents' => $documents,
                ...RequestFields::object('options', $options),
                'metadata' => (object) $metadata,
            ]),
        );

        return IndexWriteResult::fromArray(ResponseJson::decode($response, 'a JSON object'));
    }

    /**
     * @param list<string> $ids
     * @param array<string, string> $metadata
     *
     * @return list<SearchDocument>
     */
    public function getDocuments(
        string $storeName,
        string $index,
        array $ids,
        ?bool $includeContent = null,
        array $metadata = [],
    ): array {
        $response = Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('search', $storeName, 'indexes', $index, 'documents', 'get'),
            AlphaRequest::json([
                'ids' => $ids,
                ...RequestFields::optional('includeContent', $includeContent),
                'metadata' => (object) $metadata,
            ]),
        );

        return array_map(
            SearchDocument::fromArray(...),
            AlphaResponse::objects(ResponseJson::decode($response, 'a JSON object'), 'documents'),
        );
    }

    /**
     * @param list<string> $ids
     * @param array<string, mixed>|null $options
     * @param array<string, string> $metadata
     */
    public function deleteDocuments(
        string $storeName,
        string $index,
        array $ids,
        ?array $options = null,
        array $metadata = [],
    ): IndexWriteResult {
        $response = Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('search', $storeName, 'indexes', $index, 'documents', 'delete'),
            AlphaRequest::json([
                'ids' => $ids,
                ...RequestFields::object('options', $options),
                'metadata' => (object) $metadata,
            ]),
        );

        return IndexWriteResult::fromArray(ResponseJson::decode($response, 'a JSON object'));
    }

    /**
     * @param array<string, mixed>|null $query Dapr SearchQuery fields (text/native, filter, pagination, projection, sort and highlights).
     * @param array<string, string> $metadata
     */
    public function search(string $storeName, string $index, ?array $query = null, array $metadata = []): SearchResult
    {
        $response = Await::response(
            $this->transport,
            'POST',
            AlphaRequest::path('search', $storeName, 'indexes', $index, 'query'),
            AlphaRequest::json([
                ...($query === null ? [] : ['query' => AlphaQuery::json($query)]),
                'metadata' => (object) $metadata,
            ]),
        );

        return SearchResult::fromArray(ResponseJson::decode($response, 'a JSON object'));
    }
}
