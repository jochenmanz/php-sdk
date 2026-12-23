<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Closure;
use Dapr\Client\Handlers\BinaryStoreHandler;
use Dapr\Client\Handlers\SearchHandler;
use Dapr\Client\Handlers\VectorHandler;
use Dapr\Client\Search\SearchDocument;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Client\Vector\VectorRecord;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;

final class AlphaDataHandlersTest extends TestCase
{
    private function transport(array $responses, array &$history): GuzzleTransport
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        return new GuzzleTransport(new Client(['handler' => $stack]));
    }

    public function testBinaryBytesAndNestedPathsSurviveCreateOverwriteAndDownload(): void
    {
        $history = [];
        $bytes = "\x00\xff\x80binary\n";
        $handler = new BinaryStoreHandler($this->transport([
            new Response(204),
            new Response(204),
            new Response(200, [], $bytes),
            new Response(204),
        ], $history));
        $handler->set('store space', 'folder/a +%.bin', $bytes);
        $handler->set('store space', 'folder/a +%.bin', Utils::streamFor($bytes), overwrite: true);
        self::assertSame($bytes, $handler->get('store space', 'folder/a +%.bin'));
        $handler->delete('store space', 'folder/a +%.bin');
        self::assertSame(
            ['POST', 'PUT', 'GET', 'DELETE'],
            array_map(static fn(array $entry): string => $entry['request']->getMethod(), $history),
        );
        foreach ($history as $entry) {
            self::assertSame(
                '/v1.0-alpha1/binarystore/store%20space/folder%2Fa%20%2B%25.bin',
                $entry['request']->getUri()->getPath(),
            );
        }
        self::assertSame($bytes, (string) $history[0]['request']->getBody());
        self::assertSame($bytes, (string) $history[1]['request']->getBody());
        self::assertSame('application/octet-stream', $history[0]['request']->getHeaderLine('Content-Type'));
    }

    public function testBinaryDownloadRequestsStreamingAndDoesNotConsumeTheResponse(): void
    {
        $stream = Utils::streamFor("\xffstream");
        $history = [];
        $handler = new BinaryStoreHandler($this->transport([new Response(200, [], $stream)], $history));
        $download = $handler->getStream('store', 'file');
        self::assertSame($stream, $download);
        self::assertSame(0, $download->tell());
        self::assertTrue($history[0]['options']['stream']);
    }

    public function testBinaryConflictsPropagateAsSdkExceptions(): void
    {
        $history = [];
        $handler = new BinaryStoreHandler($this->transport([
            new Response(409, [], '{"errorCode":"ERR_BINARY_STORE_FILE_EXISTS","message":"exists"}'),
            new Response(404, [], '{"errorCode":"ERR_BINARY_STORE_FILE_NOT_FOUND","message":"missing"}'),
        ], $history));
        try {
            $handler->set('store', 'file', 'bytes');
            self::fail('Expected a conflict.');
        } catch (DaprException $error) {
            self::assertSame(409, $error->getCode());
        }
        $this->expectException(DaprException::class);
        $handler->get('store', 'missing');
    }

    public function testSearchIndexLifecycleEncodesPathSegmentsAndBodylessMetadata(): void
    {
        $history = [];
        $handler = new SearchHandler($this->transport([
            new Response(200),
            new Response(
                200,
                [],
                '{"index":"a/b","documentCount":"18446744073709551615","properties":{"engine":"custom"}}',
            ),
            new Response(200, [], '{"indexes":["a/b"]}'),
            new Response(200),
        ], $history));
        $handler->createIndex('s /', 'a/b', ['filterableAttributes' => 'category']);
        $info = $handler->getIndex('s /', 'a/b', ['consistency' => 'strong']);
        self::assertSame('18446744073709551615', $info->documentCount);
        self::assertSame(['engine' => 'custom'], $info->properties);
        self::assertSame(['a/b'], $handler->listIndexes('s /'));
        $handler->deleteIndex('s /', 'a/b', ['tenant' => 'a + b']);
        self::assertSame('/v1.0-alpha1/search/s%20%2F/indexes/a%2Fb', $history[0]['request']->getUri()->getPath());
        self::assertSame(
            ['metadata' => ['filterableAttributes' => 'category']],
            json_decode((string) $history[0]['request']->getBody(), true),
        );
        self::assertSame('metadata.consistency=strong', $history[1]['request']->getUri()->getQuery());
        self::assertSame('metadata.tenant=a%20%2B%20b', $history[3]['request']->getUri()->getQuery());
    }

    public function testSearchWritesEncodeContentAndRetainPartialFailureAcknowledgements(): void
    {
        $history = [];
        $handler = new SearchHandler($this->transport([
            new Response(
                200,
                [],
                '{"ack":"INDEX_ACK_COMPLETED","failedItems":[{"id":"invalid","error":{"code":3,"message":"invalid content","details":[{"@type":"provider.Detail","reason":"bad"}]}}]}',
            ),
            new Response(
                200,
                [],
                '{"documents":[{"id":"found","content":"eyJ0aXRsZSI6ImhpIn0=","metadata":{"author":"A"}},{"id":"projected"}]}',
            ),
            new Response(200, [], '{"ack":"INDEX_ACK_QUEUED"}'),
        ], $history));
        $options = [
            'mode' => 'INDEXING_MODE_WAIT_FOR_COMPLETION',
            'waitTimeout' => '1.5s',
            'onWaitTimeout' => 'INDEXING_WAIT_TIMEOUT_ACTION_FAIL_REQUEST',
        ];
        $result = $handler->indexDocuments(
            'store',
            'index',
            [new SearchDocument('found', '{"title":"hi"}', ['author' => 'A'])],
            $options,
            ['tenant' => 'T'],
        );
        self::assertSame('INDEX_ACK_COMPLETED', $result->ack);
        self::assertSame(3, $result->failedItems[0]->error->code);
        self::assertSame('bad', $result->failedItems[0]->error->details[0]['reason']);
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('eyJ0aXRsZSI6ImhpIn0=', $body['documents'][0]['content']);
        self::assertSame($options, $body['options']);
        self::assertSame(['tenant' => 'T'], $body['metadata']);
        $documents = $handler->getDocuments('store', 'index', ['found', 'missing', 'projected'], true);
        self::assertSame('{"title":"hi"}', $documents[0]->content);
        self::assertSame('', $documents[1]->content);
        self::assertSame(['author' => 'A'], $documents[0]->metadata);
        self::assertSame(
            'INDEX_ACK_QUEUED',
            $handler->deleteDocuments('store', 'index', ['missing'])->ack,
        );
        self::assertSame(
            '/v1.0-alpha1/search/store/indexes/index/documents/get',
            $history[1]['request']->getUri()->getPath(),
        );
        self::assertSame(
            '/v1.0-alpha1/search/store/indexes/index/documents/delete',
            $history[2]['request']->getUri()->getPath(),
        );
    }

    public function testSearchQueryOptionsAndOptionalResultsArePreserved(): void
    {
        $history = [];
        $handler = new SearchHandler($this->transport([
            new Response(
                200,
                [],
                '{"hits":[{"document":{"id":"1"},"score":0.75,"highlights":{"title":"<em>hi</em>"}}],"totalHits":"9007199254740993","continuationToken":"next","totalHitsRelation":"TOTAL_HITS_RELATION_ESTIMATE"}',
            ),
            new Response(200, [], '{"hits":[]}'),
        ], $history));
        $query = [
            'text' => 'hi',
            'filter' => ['category' => ['$in' => ['guide']]],
            'topK' => 2,
            'continuationToken' => 'prev',
            'returnFields' => ['title'],
            'searchFields' => ['title'],
            'highlightFields' => ['title'],
            'includeContent' => false,
            'sort' => [['field' => 'title', 'order' => 'SORT_ORDER_ASC']],
        ];
        $result = $handler->search('store', 'index', $query);
        self::assertSame($query, json_decode((string) $history[0]['request']->getBody(), true)['query']);
        self::assertSame('9007199254740993', $result->totalHits);
        self::assertSame('next', $result->continuationToken);
        self::assertSame('<em>hi</em>', $result->hits[0]->highlights['title']);
        self::assertSame(0.75, $result->hits[0]->score);
        $lastPage = $handler->search('store', 'index');
        self::assertNull($lastPage->totalHits);
        self::assertNull($lastPage->continuationToken);
        self::assertSame('TOTAL_HITS_RELATION_UNSPECIFIED', $lastPage->totalHitsRelation);
        self::assertArrayNotHasKey('query', json_decode((string) $history[1]['request']->getBody(), true));
    }

    /** @return iterable<string, array{string}> */
    public static function malformedVectorRecords(): iterable
    {
        yield 'invalid base64 payload' => ['{"records":[{"id":"x","payload":"***"}]}'];
        yield 'non-numeric value' => ['{"records":[{"id":"x","values":["one"]}]}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedVectorRecords')]
    public function testAMalformedVectorRecordIsADaprThrowable(string $body): void
    {
        $history = [];
        $handler = new VectorHandler($this->transport([new Response(200, [], $body)], $history));

        $this->expectException(\Dapr\Exceptions\MalformedResponse::class);
        $handler->getVectors('store', 'c', ['x']);
    }

    public function testVectorCollectionLifecycleAndBinaryRecordRoundTrip(): void
    {
        $history = [];
        $handler = new VectorHandler($this->transport([
            new Response(200),
            new Response(
                200,
                [],
                '{"collection":"c/d","dimensions":2,"metric":"DISTANCE_METRIC_COSINE","recordCount":"123","properties":{"backend":"custom"}}',
            ),
            new Response(200, [], '{"collections":["c/d"]}'),
            new Response(200, [], '{"ack":"INDEX_ACK_QUEUED","failedItems":[]}'),
            new Response(
                200,
                [],
                '{"records":[{"id":"x","values":[1,0.5],"payload":"AP+A","metadata":{"nested":{"key":true}}},{"id":"without"}]}',
            ),
            new Response(200, [], '{"ack":"INDEX_ACK_COMPLETED"}'),
            new Response(200),
        ], $history));
        $handler->createCollection('store space', 'c/d', 2, 'DISTANCE_METRIC_COSINE', ['index' => 'flat']);
        $info = $handler->getCollection('store space', 'c/d', ['tenant' => 'T']);
        self::assertSame(2, $info->dimensions);
        self::assertSame('123', $info->recordCount);
        self::assertSame(['c/d'], $handler->listCollections('store space'));
        $record = new VectorRecord('x', [1, 0.5], "\x00\xff\x80", ['nested' => ['key' => true]]);
        self::assertSame('INDEX_ACK_QUEUED', $handler->upsertVectors('store space', 'c/d', [$record])->ack);
        $body = json_decode((string) $history[3]['request']->getBody(), true);
        self::assertSame('AP+A', $body['records'][0]['payload']);
        self::assertSame(['nested' => ['key' => true]], $body['records'][0]['metadata']);
        $found = $handler->getVectors('store space', 'c/d', ['x', 'missing'], true);
        self::assertSame("\x00\xff\x80", $found[0]->payload);
        self::assertSame([1, 0.5], $found[0]->values);
        self::assertNull($found[1]->payload);
        self::assertNull($found[1]->metadata);
        self::assertSame([], $found[1]->values);
        self::assertSame('INDEX_ACK_COMPLETED', $handler->deleteVectors('store space', 'c/d', ['x'])->ack);
        $handler->deleteCollection('store space', 'c/d', ['tenant' => 'T']);
        self::assertSame(
            '/v1.0-alpha1/vector/store%20space/collections/c%2Fd',
            $history[0]['request']->getUri()->getPath(),
        );
        self::assertSame('metadata.tenant=T', $history[1]['request']->getUri()->getQuery());
        self::assertSame(
            '/v1.0-alpha1/vector/store%20space/collections/c%2Fd/vectors/get',
            $history[4]['request']->getUri()->getPath(),
        );
        self::assertSame(
            '/v1.0-alpha1/vector/store%20space/collections/c%2Fd/vectors/delete',
            $history[5]['request']->getUri()->getPath(),
        );
    }

    public function testVectorQueryAndBatchKeepMetricThresholdAndPerQueryErrors(): void
    {
        $history = [];
        $handler = new VectorHandler($this->transport([
            new Response(
                200,
                [],
                '{"metric":"DISTANCE_METRIC_EUCLIDEAN","matches":[{"record":{"id":"near"},"score":0.25}]}',
            ),
            new Response(
                200,
                [],
                '{"results":[{"response":{"matches":[],"metric":"DISTANCE_METRIC_COSINE"}},{"error":{"code":3,"message":"invalid query","details":[{"@type":"type.googleapis.com/google.rpc.BadRequest","fieldViolations":[{"field":"queries[1]"}]}]}}]}',
            ),
        ], $history));
        $query = [
            'vector' => ['values' => [0.1, 0.2]],
            'topK' => 2,
            'filter' => ['active' => true],
            'includeValues' => false,
            'includePayload' => true,
            'metric' => 'DISTANCE_METRIC_EUCLIDEAN',
            'scoreThreshold' => 0.5,
        ];
        $result = $handler->queryVectors('store', 'collection', $query, ['tenant' => 'T']);
        self::assertSame('DISTANCE_METRIC_EUCLIDEAN', $result->metric);
        self::assertSame(0.25, $result->matches[0]->score);
        self::assertSame('near', $result->matches[0]->record->id);
        self::assertSame($query, json_decode((string) $history[0]['request']->getBody(), true)['query']);
        $batch = $handler->batchQueryVectors('store', 'collection', [['byId' => 'near'], []]);
        self::assertSame('DISTANCE_METRIC_COSINE', $batch[0]->response->metric);
        self::assertNull($batch[0]->error);
        self::assertNull($batch[1]->response);
        self::assertSame(3, $batch[1]->error->code);
        self::assertSame('queries[1]', $batch[1]->error->details[0]['fieldViolations'][0]['field']);
        self::assertSame(
            '/v1.0-alpha1/vector/store/collections/collection/batch-query',
            $history[1]['request']->getUri()->getPath(),
        );
        self::assertStringContainsString('"queries":[{"byId":"near"},{}]', (string) $history[1]['request']->getBody());
    }

    public function testEmptyQueryObjectsAreSentAsProtobufObjectsInsteadOfLists(): void
    {
        $history = [];
        $transport = $this->transport([
            new Response(200, [], '{"hits":[]}'),
            new Response(200, [], '{"matches":[]}'),
            new Response(200, [], '{"results":[]}'),
        ], $history);
        new SearchHandler($transport)->search('store', 'index', ['native' => [], 'filter' => []]);
        new VectorHandler($transport)->queryVectors('store', 'collection', ['vector' => [], 'filter' => []]);
        new VectorHandler($transport)->batchQueryVectors('store', 'collection', [['byId' => 'id', 'filter' => []]]);
        self::assertStringContainsString(
            '"query":{"native":{},"filter":{}}',
            (string) $history[0]['request']->getBody(),
        );
        self::assertStringContainsString(
            '"query":{"vector":{},"filter":{}}',
            (string) $history[1]['request']->getBody(),
        );
        self::assertStringContainsString(
            '"queries":[{"byId":"id","filter":{}}]',
            (string) $history[2]['request']->getBody(),
        );
    }

    public function testSearchAndVectorErrorsDoNotBecomeSuccessfulEmptyResults(): void
    {
        $history = [];
        $transport = $this->transport([
            new Response(404, [], '{"errorCode":"NOT_FOUND","message":"index missing"}'),
            new Response(503, [], '{"errorCode":"UNAVAILABLE","message":"provider down"}'),
        ], $history);
        try {
            new SearchHandler($transport)
                ->search('store', 'index');
            self::fail('Expected search error.');
        } catch (DaprException $error) {
            self::assertSame(404, $error->getCode());
        }
        $this->expectException(DaprException::class);
        new VectorHandler($transport)->queryVectors('store', 'collection', ['byId' => 'id']);
    }

    /** @return iterable<string, array{Closure(SearchHandler, VectorHandler, array<string, mixed>): mixed, string}> */
    public static function requestsWithOptions(): iterable
    {
        yield 'index documents' => [
            static fn(SearchHandler $s, VectorHandler $v, array $m): mixed => $s->indexDocuments('s', 'i', [], ['a' => 1], $m),
            '{"documents":[],"options":{"a":1},"metadata":%s}',
        ];
        yield 'get documents' => [
            static fn(SearchHandler $s, VectorHandler $v, array $m): mixed => $s->getDocuments('s', 'i', ['d1'], false, $m),
            '{"ids":["d1"],"includeContent":false,"metadata":%s}',
        ];
        yield 'delete documents' => [
            static fn(SearchHandler $s, VectorHandler $v, array $m): mixed => $s->deleteDocuments('s', 'i', ['d1'], ['a' => 1], $m),
            '{"ids":["d1"],"options":{"a":1},"metadata":%s}',
        ];
        yield 'search' => [
            static fn(SearchHandler $s, VectorHandler $v, array $m): mixed => $s->search('s', 'i', null, $m),
            '{"metadata":%s}',
        ];
        yield 'create a collection' => [
            static fn(SearchHandler $s, VectorHandler $v, array $m): mixed => $v->createCollection('v', 'c', 3, 'COSINE', $m),
            '{"dimensions":3,"metric":"COSINE","metadata":%s}',
        ];
        yield 'upsert vectors' => [
            static fn(SearchHandler $s, VectorHandler $v, array $m): mixed => $v->upsertVectors('v', 'c', [], ['a' => 1], $m),
            '{"records":[],"options":{"a":1},"metadata":%s}',
        ];
        yield 'get vectors' => [
            static fn(SearchHandler $s, VectorHandler $v, array $m): mixed => $v->getVectors('v', 'c', ['r1'], true, $m),
            '{"ids":["r1"],"includeValues":true,"metadata":%s}',
        ];
        yield 'delete vectors' => [
            static fn(SearchHandler $s, VectorHandler $v, array $m): mixed => $v->deleteVectors('v', 'c', ['r1'], ['a' => 1], $m),
            '{"ids":["r1"],"options":{"a":1},"metadata":%s}',
        ];
        yield 'batch query' => [
            static fn(SearchHandler $s, VectorHandler $v, array $m): mixed => $v->batchQueryVectors('v', 'c', [], $m),
            '{"queries":[],"metadata":%s}',
        ];
    }

    /** @param Closure(SearchHandler, VectorHandler, array<string, mixed>): mixed $call */
    #[\PHPUnit\Framework\Attributes\DataProvider('requestsWithOptions')]
    public function testARequestCarriesEveryArgumentAndMetadataIsAlwaysAnObject(Closure $call, string $body): void
    {
        $history = [];
        $transport = $this->transport([new Response(200, [], '{}'), new Response(200, [], '{}')], $history);

        foreach ([[], ['key' => 'value']] as $metadata) {
            $call(new SearchHandler($transport), new VectorHandler($transport), $metadata);
        }

        self::assertSame(
            [sprintf($body, '{}'), sprintf($body, '{"key":"value"}')],
            array_map(static fn(array $entry): string => (string) $entry['request']->getBody(), $history),
        );
        self::assertSame('application/json', $history[0]['request']->getHeaderLine('Content-Type'));
    }
}
