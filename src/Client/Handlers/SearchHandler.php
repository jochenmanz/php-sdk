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
use Dapr\Concurrency\Await;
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
        Await::on($this->createIndexRequest($storeName, $index, $metadata), $this->transport);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<null> */
    private function createIndexRequest(string $storeName, string $index, array $metadata = []): PromiseInterface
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
        return Await::on($this->getIndexRequest($storeName, $index, $metadata), $this->transport);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<IndexInfo> */
    private function getIndexRequest(string $storeName, string $index, array $metadata = []): PromiseInterface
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
        return Await::on($this->listIndexesRequest($storeName, $metadata), $this->transport);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<list<string>> */
    private function listIndexesRequest(string $storeName, array $metadata = []): PromiseInterface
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
        Await::on($this->deleteIndexRequest($storeName, $index, $metadata), $this->transport);
    }

    /** @param array<string, string> $metadata
     * @return PromiseInterface<null> */
    private function deleteIndexRequest(string $storeName, string $index, array $metadata = []): PromiseInterface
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
        return Await::on(
            $this->indexDocumentsRequest($storeName, $index, $documents, $options, $metadata),
            $this->transport,
        );
    }

    /** @param list<SearchDocument> $documents
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata
     * @return PromiseInterface<IndexWriteResult> */
    private function indexDocumentsRequest(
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
        return Await::on(
            $this->getDocumentsRequest($storeName, $index, $ids, $includeContent, $metadata),
            $this->transport,
        );
    }

    /** @param list<string> $ids
     * @param array<string, string> $metadata
     * @return PromiseInterface<list<SearchDocument>> */
    private function getDocumentsRequest(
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
        return Await::on(
            $this->deleteDocumentsRequest($storeName, $index, $ids, $options, $metadata),
            $this->transport,
        );
    }

    /** @param list<string> $ids
     * @param array<array-key, mixed>|null $options
     * @param array<string, string> $metadata
     * @return PromiseInterface<IndexWriteResult> */
    private function deleteDocumentsRequest(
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
        return Await::on($this->searchRequest($storeName, $index, $query, $metadata), $this->transport);
    }

    /** @param array<array-key, mixed>|null $query Dapr SearchQuery fields (text/native, filter, pagination, projection, sort and highlights).
     * @param array<string, string> $metadata
     * @return PromiseInterface<SearchResult> */
    private function searchRequest(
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
