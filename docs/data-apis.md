# Binary store, search and vector

These APIs require Dapr 1.19 alpha components. The HTTP client exposes `binaryStore`, `search` and `vector`; each
operation has a typed promise-returning `...Async` counterpart. Component capabilities and query options can differ
by provider. Alpha contracts may change with the runtime.

## Binary store

```php
$client = \Dapr\Client\DaprClient::create();
$client->binaryStore->set('files', 'invoices/123.pdf', $pdfBytes);
$bytes = $client->binaryStore->get('files', 'invoices/123.pdf');
$client->binaryStore->set('files', 'invoices/123.pdf', $replacementStream, overwrite: true);

$stream = $client->binaryStore->getStream('files', 'invoices/123.pdf');
try {
    while (!$stream->eof()) {
        echo $stream->read(8192);
    }
} finally {
    $stream->close();
}
$client->binaryStore->delete('files', 'invoices/123.pdf');
```

`set()` accepts a byte string or PSR stream. It rejects an existing filename unless `overwrite` is true. `get()`
materializes the response as a string; use `getStream()` for large objects. Filenames, including slashes, are encoded
as a single API path segment. Streamed responses keep the client's finite timeout; close a returned stream when done.

## Search

```php
use Dapr\Client\Search\SearchDocument;

$client->search->createIndex('search', 'articles');
$write = $client->search->indexDocuments('search', 'articles', [
    new SearchDocument('one', '{"title":"Dapr workflows"}', ['source' => 'guide']),
], ['mode' => 'INDEXING_MODE_WAIT_FOR_COMPLETION', 'waitTimeout' => '10s']);

$results = $client->search->search('search', 'articles', [
    'text' => 'workflows',
    'topK' => 10,
    'includeContent' => true,
]);
foreach ($results->hits as $hit) {
    echo $hit->document->id;
}
```

The handler also exposes `getIndex`, `listIndexes`, `deleteIndex`, `getDocuments` and `deleteDocuments`.
`SearchDocument::content` contains the original bytes, not a base64-encoded string supplied by the caller. The SDK
encodes and decodes the HTTP protobuf representation. Request arrays preserve provider-specific query, metadata,
indexing and continuation options. Configure filterable fields in the component/index before using filters.

Writes can complete immediately or be queued. Inspect `ack` and `failedItems`; a successful HTTP request can still
contain document failures. Do not blindly repeat successful items. Search results preserve continuation and optional
counts; large 64-bit counts remain strings rather than losing precision.

## Vector search

```php
use Dapr\Client\Vector\VectorRecord;

$client->vector->createCollection('vectors', 'articles', 3, 'DISTANCE_METRIC_COSINE');
$write = $client->vector->upsertVectors('vectors', 'articles', [
    new VectorRecord('one', [0.1, 0.2, 0.3], 'original bytes', ['category' => 'guide']),
], ['mode' => 'INDEXING_MODE_WAIT_FOR_COMPLETION', 'waitTimeout' => '10s']);

$result = $client->vector->queryVectors('vectors', 'articles', [
    'vector' => ['values' => [0.1, 0.2, 0.3]],
    'topK' => 5,
    'includePayload' => true,
]);
foreach ($result->matches as $match) {
    echo $match->record->id;
}
```

Other operations are `getCollection`, `listCollections`, `deleteCollection`, `getVectors`, `deleteVectors` and
`batchQueryVectors`. Queries may select an explicit vector or `byId`; a provider may exclude the source record from
by-ID results. Metrics, filters, payload support and indexing options depend on the provider. The SDK does not
calculate embeddings; supply vectors with the collection's dimensions.

Batch query results carry an independent response or error for each query. Likewise, vector writes can report
per-record failures. Inspect these results before retrying. Payloads are byte strings and are encoded by the SDK for
HTTP transport.
