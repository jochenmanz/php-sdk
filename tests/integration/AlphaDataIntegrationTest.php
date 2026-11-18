<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Client\DaprHttpClient;
use Dapr\Client\Search\SearchDocument;
use Dapr\Client\Vector\VectorRecord;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;

/** Requires Dapr 1.19 and explicit component names; search/vector can use native Meilisearch. */
final class AlphaDataIntegrationTest extends TestCase
{
    private function component(string $variable): string
    {
        $name = getenv($variable);
        if ($name === false || $name === '') {
            self::markTestSkipped("Set {$variable} to run against a configured Dapr 1.19 alpha component.");
        }
        return $name;
    }

    public function testBinaryStoreCreateConflictOverwriteStreamingAndDelete(): void
    {
        $store = $this->component('DAPR_TEST_BINARY_STORE');
        $handler = DaprClient::create(httpClient: DaprHttpClient::fromEnvironment())->binaryStore;
        $file = 'sdk-tests/' . bin2hex(random_bytes(8)) . '.bin';
        $bytes = "\x00\xff\x80binary";
        $handler->set($store, $file, $bytes);
        try {
            self::assertSame($bytes, $handler->get($store, $file));
            try {
                $handler->set($store, $file, 'must not replace');
                self::fail('Creating an existing binary file must fail.');
            } catch (DaprException $error) {
                self::assertSame(409, $error->getCode());
            }
            $handler->setAsync($store, $file, Utils::streamFor($bytes . ' replaced'), true)->wait();
            $stream = $handler->getStreamAsync($store, $file)->wait();
            self::assertSame($bytes . ' replaced', $stream->getContents());
            $stream->close();
        } finally {
            $handler->delete($store, $file);
        }
        $this->expectException(DaprException::class);
        $handler->get($store, $file);
    }

    public function testSearchIndexDocumentsQueriesAndDeletes(): void
    {
        $store = $this->component('DAPR_TEST_SEARCH_STORE');
        $handler = DaprClient::create(httpClient: DaprHttpClient::fromEnvironment())->search;
        $index = 'sdk_search_' . bin2hex(random_bytes(6));
        $handler->createIndex($store, $index, ['filterableAttributes' => 'category']);
        try {
            self::assertSame($index, $handler->getIndex($store, $index)->index);
            self::assertContains($index, $handler->listIndexes($store));
            $write = $handler->indexDocuments(
                $store,
                $index,
                [
                    new SearchDocument('one', '{"title":"portable search","category":"guide"}', ['source' => 'sdk']),
                    new SearchDocument('two', '{"title":"other document","category":"reference"}'),
                    new SearchDocument('invalid', '["not an object"]'),
                ],
                self::waitOptions(),
            );
            self::assertSame('INDEX_ACK_COMPLETED', $write->ack);
            self::assertCount(1, $write->failedItems);
            self::assertSame('invalid', $write->failedItems[0]->id);
            self::assertSame(3, $write->failedItems[0]->error->code);
            $documents = $handler->getDocuments($store, $index, ['one', 'absent'], true);
            self::assertCount(1, $documents);
            self::assertSame('portable search', json_decode($documents[0]->content, true)['title']);
            self::assertSame(['source' => 'sdk'], $documents[0]->metadata);
            $result = $handler->search($store, $index, [
                'text' => 'portable',
                'filter' => ['category' => 'guide'],
                'includeContent' => true,
                'topK' => 1,
            ]);
            self::assertCount(1, $result->hits);
            self::assertSame('one', $result->hits[0]->document->id);
            self::assertSame(
                'INDEX_ACK_COMPLETED',
                $handler->deleteDocuments($store, $index, ['one', 'two'], self::waitOptions())->ack,
            );
            self::assertSame([], $handler->getDocuments($store, $index, ['one', 'two']));
        } finally {
            $handler->deleteIndex($store, $index);
        }
    }

    public function testVectorCollectionRecordsSimilarityAndIndependentBatchErrors(): void
    {
        $store = $this->component('DAPR_TEST_VECTOR_STORE');
        $handler = DaprClient::create(httpClient: DaprHttpClient::fromEnvironment())->vector;
        $collection = 'sdk_vector_' . bin2hex(random_bytes(6));
        $handler->createCollection($store, $collection, 2, 'DISTANCE_METRIC_COSINE');
        try {
            self::assertSame(2, $handler->getCollection($store, $collection)->dimensions);
            self::assertContains($collection, $handler->listCollections($store));
            $write = $handler->upsertVectors(
                $store,
                $collection,
                [
                    new VectorRecord('one', [1.0, 0.0], "\x00\xff\x80", ['category' => 'guide']),
                    new VectorRecord('two', [0.0, 1.0], null, ['category' => 'other']),
                ],
                self::waitOptions(),
            );
            self::assertSame('INDEX_ACK_COMPLETED', $write->ack);
            self::assertSame([], $write->failedItems);
            $records = $handler->getVectors($store, $collection, ['one', 'absent'], true);
            self::assertCount(1, $records);
            self::assertSame("\x00\xff\x80", $records[0]->payload);
            self::assertSame([1, 0], $records[0]->values);
            $result = $handler->queryVectors($store, $collection, [
                'vector' => ['values' => [1.0, 0.0]],
                'topK' => 1,
                'includePayload' => true,
                'filter' => ['category' => 'guide'],
            ]);
            self::assertSame('DISTANCE_METRIC_COSINE', $result->metric);
            self::assertSame('one', $result->matches[0]->record->id);
            self::assertSame("\x00\xff\x80", $result->matches[0]->record->payload);
            $batch = $handler->batchQueryVectors($store, $collection, [
                ['vector' => ['values' => [1.0, 0.0]], 'topK' => 1],
                [],
                ['byId' => 'one', 'topK' => 1],
            ]);
            self::assertSame('one', $batch[0]->response->matches[0]->record->id);
            self::assertSame(3, $batch[1]->error->code);
            // Provider by-ID similarity may exclude the source record (Meilisearch does).
            self::assertSame('DISTANCE_METRIC_COSINE', $batch[2]->response->metric);
            self::assertCount(1, $batch[2]->response->matches);
            self::assertSame(
                'INDEX_ACK_COMPLETED',
                $handler->deleteVectors($store, $collection, ['one', 'two'], self::waitOptions())->ack,
            );
            self::assertSame([], $handler->getVectors($store, $collection, ['one', 'two']));
        } finally {
            $handler->deleteCollection($store, $collection);
        }
    }

    private static function waitOptions(): array
    {
        return [
            'mode' => 'INDEXING_MODE_WAIT_FOR_COMPLETION',
            'waitTimeout' => '10s',
            'onWaitTimeout' => 'INDEXING_WAIT_TIMEOUT_ACTION_FAIL_REQUEST',
        ];
    }
}
