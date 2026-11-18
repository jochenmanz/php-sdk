<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\AlphaQuery;
use Dapr\Client\Internal\AlphaResponse;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Search\IndexInfo;
use Dapr\Client\Search\IndexWriteResult;
use Dapr\Client\Search\SearchDocument;
use Dapr\Client\Search\SearchResult;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Helpers\JsonHelper;
use Dapr\Helpers\MetadataQuery;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

/** Dapr 1.19 search API (alpha1). Query/options arrays use protobuf JSON field names. */
// @mago-expect lint:too-many-methods — each alpha search operation has blocking and async twins.
class SearchHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /** @param array<string, string> $metadata */
    public function createIndex(string $storeName, string $index, array $metadata = []): void
    {
        $this->createIndexAsync($storeName, $index, $metadata)->wait(true);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<null> */
    public function createIndexAsync(string $storeName, string $index, array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/search/' . rawurlencode($storeName) . '/indexes/' . rawurlencode($index),
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) ($metadata === [] ? [] : ['metadata' => (object) $metadata])),
                ],
            ),
            static fn(ResponseInterface $response): null => null,
        );
    }

    /** @param array<string, string> $metadata */
    public function getIndex(string $storeName, string $index, array $metadata = []): IndexInfo
    {
        return $this->getIndexAsync($storeName, $index, $metadata)->wait(true);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<IndexInfo> */
    public function getIndexAsync(string $storeName, string $index, array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request(
                'GET',
                '/v1.0-alpha1/search/' . rawurlencode($storeName) . '/indexes/' . rawurlencode($index),
                ['query' => MetadataQuery::from($metadata)],
            ),
            static fn(ResponseInterface $response): IndexInfo => IndexInfo::fromArray(AlphaResponse::decode($response)),
        );
    }

    /** @param array<string, string> $metadata
     * @return list<string> */
    public function listIndexes(string $storeName, array $metadata = []): array
    {
        return $this->listIndexesAsync($storeName, $metadata)->wait(true);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<list<string>> */
    public function listIndexesAsync(string $storeName, array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', '/v1.0-alpha1/search/' . rawurlencode($storeName) . '/indexes', [
                'query' => MetadataQuery::from($metadata),
            ]),
            static fn(ResponseInterface $response): array => array_values(AlphaResponse::strings(
                AlphaResponse::decode($response),
                'indexes',
            )),
        );
    }

    /** @param array<string, string> $metadata */
    public function deleteIndex(string $storeName, string $index, array $metadata = []): void
    {
        $this->deleteIndexAsync($storeName, $index, $metadata)->wait(true);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<null> */
    public function deleteIndexAsync(string $storeName, string $index, array $metadata = []): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request(
                'DELETE',
                '/v1.0-alpha1/search/' . rawurlencode($storeName) . '/indexes/' . rawurlencode($index),
                ['query' => MetadataQuery::from($metadata)],
            ),
            static fn(ResponseInterface $response): null => null,
        );
    }

    /** @param list<SearchDocument> $documents
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata */
    public function indexDocuments(
        string $storeName,
        string $index,
        array $documents,
        ?array $options = null,
        array $metadata = [],
    ): IndexWriteResult {
        return $this->indexDocumentsAsync($storeName, $index, $documents, $options, $metadata)->wait(true);
    }

    /** @param list<SearchDocument> $documents
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata
     * @return PromiseInterface<IndexWriteResult> */
    public function indexDocumentsAsync(
        string $storeName,
        string $index,
        array $documents,
        ?array $options = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/search/'
                . rawurlencode($storeName)
                . '/indexes'
                . '/'
                . rawurlencode($index)
                . '/documents',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) [
                        'documents' => $documents,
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
     * @return list<SearchDocument> */
    public function getDocuments(
        string $storeName,
        string $index,
        array $ids,
        ?bool $includeContent = null,
        array $metadata = [],
    ): array {
        return $this->getDocumentsAsync($storeName, $index, $ids, $includeContent, $metadata)->wait(true);
    }

    /** @param list<string> $ids
     * @param array<string, string> $metadata
     * @return PromiseInterface<list<SearchDocument>> */
    public function getDocumentsAsync(
        string $storeName,
        string $index,
        array $ids,
        ?bool $includeContent = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/search/'
                . rawurlencode($storeName)
                . '/indexes'
                . '/'
                . rawurlencode($index)
                . '/documents/get',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) [
                        'ids' => $ids,
                        ...($includeContent === null ? [] : ['includeContent' => $includeContent]),
                        'metadata' => (object) $metadata,
                    ]),
                ],
            ),
            static fn(ResponseInterface $response): array => array_map(
                SearchDocument::fromArray(...),
                AlphaResponse::objects(AlphaResponse::decode($response), 'documents'),
            ),
        );
    }

    /** @param list<string> $ids
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata */
    public function deleteDocuments(
        string $storeName,
        string $index,
        array $ids,
        ?array $options = null,
        array $metadata = [],
    ): IndexWriteResult {
        return $this->deleteDocumentsAsync($storeName, $index, $ids, $options, $metadata)->wait(true);
    }

    /** @param list<string> $ids
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata
     * @return PromiseInterface<IndexWriteResult> */
    public function deleteDocumentsAsync(
        string $storeName,
        string $index,
        array $ids,
        ?array $options = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/search/'
                . rawurlencode($storeName)
                . '/indexes'
                . '/'
                . rawurlencode($index)
                . '/documents/delete',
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

    /** @param array<array-key, mixed>|null $query Dapr SearchQuery fields (text/native, filter, pagination, projection, sort and highlights).
     * @param array<string, string> $metadata */
    public function search(string $storeName, string $index, ?array $query = null, array $metadata = []): SearchResult
    {
        return $this->searchAsync($storeName, $index, $query, $metadata)->wait(true);
    }

    /** @param array<array-key, mixed>|null $query Dapr SearchQuery fields (text/native, filter, pagination, projection, sort and highlights).
     * @param array<string, string> $metadata
     * @return PromiseInterface<SearchResult> */
    public function searchAsync(
        string $storeName,
        string $index,
        ?array $query = null,
        array $metadata = [],
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha1/search/' . rawurlencode($storeName) . '/indexes/' . rawurlencode($index) . '/query',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => JsonHelper::encode((object) [
                        ...($query === null ? [] : ['query' => AlphaQuery::json($query)]),
                        'metadata' => (object) $metadata,
                    ]),
                ],
            ),
            static fn(ResponseInterface $response): SearchResult => SearchResult::fromArray(AlphaResponse::decode(
                $response,
            )),
        );
    }
}
