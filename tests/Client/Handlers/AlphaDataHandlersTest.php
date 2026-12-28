<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DaprClient;
use Dapr\Client\Search\SearchDocument;
use Dapr\Client\Vector\VectorRecord;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;

final class AlphaDataHandlersTest extends TestCase
{
    public function testFilesAreBytesAndMayBeStreamed(): void
    {
        $stream = Utils::streamFor("\xffstream");
        $transport = new MockTransport([new Response(200, [], "\x00\xff\x80\n"), new Response(200, [], $stream)]);
        $files = DaprClient::over($transport)->binaryStore;

        self::assertSame("\x00\xff\x80\n", $files->get('store', 'file'));
        self::assertSame([$stream, 0], [$files->getStream('store', 'file'), $stream->tell()]);
        self::assertTrue($transport->history[1]['options']['stream']);
    }

    public function testIndexesAndCollectionsAreDescribed(): void
    {
        $dapr = DaprClient::over(new MockTransport([
            new Response(200, [], '{"index":"a/b","documentCount":"18446744073709551615","properties":{"engine":"custom"}}'),
            new Response(200, [], '{"indexes":["a/b"]}'),
            new Response(200, [], '{"collection":"c","dimensions":2,"metric":"COSINE","recordCount":"123"}'),
            new Response(200, [], '{"collections":["c"]}'),
        ]));

        $index = $dapr->search->getIndex('s', 'a/b');
        self::assertSame(['18446744073709551615', ['engine' => 'custom']], [$index->documentCount, $index->properties]);
        self::assertSame(['a/b'], $dapr->search->listIndexes('s'));
        $collection = $dapr->vector->getCollection('s', 'c');
        self::assertSame([2, '123'], [$collection->dimensions, $collection->recordCount]);
        self::assertSame(['c'], $dapr->vector->listCollections('s'));
    }

    public function testDocumentsAreWrittenAndReadWithTheirContentAndFailures(): void
    {
        $transport = new MockTransport([
            new Response(200, [], '{"ack":"INDEX_ACK_COMPLETED","failedItems":[{"id":"invalid","error":{"code":3,"message":"m","details":[{"reason":"bad"}]}}]}'),
            new Response(200, [], '{"documents":[{"id":"found","content":"eyJ0aXRsZSI6ImhpIn0=","metadata":{"author":"A"}},{"id":"projected"}]}'),
            new Response(200, [], '{"ack":"INDEX_ACK_QUEUED"}'),
        ]);
        $search = DaprClient::over($transport)->search;

        $written = $search->indexDocuments('store', 'index', [new SearchDocument('found', '{"title":"hi"}', ['author' => 'A'])]);
        self::assertSame('INDEX_ACK_COMPLETED', $written->ack);
        self::assertSame([3, 'bad'], [$written->failedItems[0]->error->code, $written->failedItems[0]->error->details[0]['reason']]);
        self::assertStringContainsString('{"id":"found","content":"eyJ0aXRsZSI6ImhpIn0="', (string) $transport->lastRequest()?->getBody());

        [$found, $projected] = $search->getDocuments('store', 'index', ['found', 'missing', 'projected'], true);
        self::assertSame(['{"title":"hi"}', ['author' => 'A'], ''], [$found->content, $found->metadata, $projected->content]);
        self::assertSame('INDEX_ACK_QUEUED', $search->deleteDocuments('store', 'index', ['missing'])->ack);
    }

    public function testASearchReturnsItsHitsAndHowToGoOn(): void
    {
        $search = DaprClient::over(new MockTransport([
            new Response(200, [], '{"hits":[{"document":{"id":"1"},"score":0.75,"highlights":{"title":"<em>hi</em>","text":"<em>you</em>"}}],"totalHits":"9007199254740993","continuationToken":"next"}'),
            new Response(200, [], '{"hits":[]}'),
        ]))->search;

        $page = $search->search('store', 'index');
        self::assertSame(['9007199254740993', 'next'], [$page->totalHits, $page->continuationToken]);
        self::assertSame(
            ['1', 0.75, ['title' => '<em>hi</em>', 'text' => '<em>you</em>']],
            [$page->hits[0]->document->id, $page->hits[0]->score, $page->hits[0]->highlights],
        );
        $last = $search->search('store', 'index');
        self::assertSame([null, null, 'TOTAL_HITS_RELATION_UNSPECIFIED'], [$last->totalHits, $last->continuationToken, $last->totalHitsRelation]);
    }

    public function testVectorsAreRead(): void
    {
        $vector = DaprClient::over(new MockTransport([
            new Response(200, [], '{"records":[{"id":"x","values":[1,0.5],"payload":"AP+A","metadata":{"nested":{"key":true}}},{"id":"without"}]}'),
        ]))->vector;

        self::assertEquals(
            [new VectorRecord('x', [1, 0.5], "\x00\xff\x80", ['nested' => ['key' => true]]), new VectorRecord('without', [])],
            $vector->getVectors('store', 'c', ['x', 'missing', 'without']),
        );
    }

    /** Dapr leaves out what has its default value, and JSON has no number for a score that is none. */
    public function testMissingFieldsHaveTheirDefaults(): void
    {
        $dapr = DaprClient::over(new MockTransport([
            new Response(200, [], '{}'),
            new Response(200, [], '{"hits":[{}]}'),
            new Response(200, [], '{"collection":null}'),
            new Response(200, [], '{"matches":[{"score":"-Infinity"},{"score":"Infinity"},{"score":1},{"score":"NaN"}]}'),
        ]));

        $index = $dapr->search->getIndex('s', 'i');
        self::assertSame(['', '0', []], [$index->index, $index->documentCount, $index->properties]);
        [$hit] = $dapr->search->search('s', 'i')->hits;
        self::assertSame(['', '', 0.0, []], [$hit->document->id, $hit->document->content, $hit->score, $hit->highlights]);
        $collection = $dapr->vector->getCollection('s', 'c');
        self::assertSame(['', 0, '0'], [$collection->collection, $collection->dimensions, $collection->recordCount]);
        [$match, $best, $whole, $none] = $dapr->vector->queryVectors('s', 'c', [])->matches;
        self::assertSame([INF, 1.0], [$best->score, $whole->score]);
        self::assertNan($none->score);
        self::assertSame(['', [], null, null, -INF], [$match->record->id, $match->record->values, $match->record->payload, $match->record->metadata, $match->score]);
    }

    /** Dapr refuses the empty list that PHP makes of an empty map. */
    public function testAnEmptyMapInAQueryStaysAMap(): void
    {
        $transport = new MockTransport([new Response(200, [], '{}')]);

        DaprClient::over($transport)->vector->queryVectors('s', 'c', ['native' => [], 'topK' => 3]);

        $sent = json_decode((string) $transport->lastRequest()?->getBody(), flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"native":{}', json_encode($sent, JSON_THROW_ON_ERROR));
    }

    public function testVectorQueriesReturnMatchesOrTheirOwnError(): void
    {
        $vector = DaprClient::over(new MockTransport([
            new Response(200, [], '{"metric":"DISTANCE_METRIC_EUCLIDEAN","matches":[{"record":{"id":"near"},"score":0.25}]}'),
            new Response(200, [], '{"results":[{"response":{"matches":[],"metric":"DISTANCE_METRIC_COSINE"}},{"error":{"code":3,"message":"invalid query","details":[{"field":"queries[1]"}]}}]}'),
        ]))->vector;

        $result = $vector->queryVectors('store', 'c', ['byId' => 'x']);
        self::assertSame(['DISTANCE_METRIC_EUCLIDEAN', 'near', 0.25], [$result->metric, $result->matches[0]->record->id, $result->matches[0]->score]);
        [$answered, $failed] = $vector->batchQueryVectors('store', 'c', [['byId' => 'near'], []]);
        self::assertSame(['DISTANCE_METRIC_COSINE', null], [$answered->response?->metric, $answered->error]);
        self::assertNull($failed->response);
        self::assertSame([3, 'queries[1]'], [$failed->error?->code, $failed->error?->details[0]['field']]);
    }
}
