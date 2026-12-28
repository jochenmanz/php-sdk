<?php

declare(strict_types=1);

namespace Dapr\Tests\Client;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\DaprClient;
use Dapr\Client\Internal\Transport\PollableTransport;
use Dapr\Client\JobFailurePolicy;
use Dapr\Client\StateTransactionRequest;
use Dapr\Client\Vector\VectorRecord;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DaprException;
use Dapr\State\Internal\Transaction;
use Dapr\State\StateItem;
use Dapr\Testing\FakeSidecar;
use Dapr\Tests\Mocks\MockTransport;
use Dapr\Tests\Mocks\VirtualSidecar;
use DateInterval;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the operations of the client have in common: each sends one exact HTTP request and lets other tasks go on while it
 * waits. What an operation makes of the answer is tested with its building block.
 */
final class OperationsTest extends TestCase
{
    private const string ACTOR = '/v1.0/actors/my%20type/a%2Fb%3F%25';

    private const string BYTES = "\x00\xFF\n";

    /**
     * @return iterable<string, array{0: Closure(DaprClient): mixed, 1: string, 2?: string, 3?: array<string, string>}>
     *     call, request line, body and headers
     */
    public static function operations(): iterable
    {
        yield from self::stateAndActors();
        yield from self::messaging();
        yield from self::workflows();
        yield from self::otherBuildingBlocks();
        yield from self::alphaStores();
    }

    private static function stateAndActors(): iterable
    {
        yield 'state get' => [
            static fn(DaprClient $dapr) => $dapr->state->get('my store', 'a/b', consistency: Consistency::StrongFirstWrite, metadata: ['zone' => 'a b']),
            'GET /v1.0/state/my%20store/a%2Fb?metadata.zone=a%20b&consistency=strong&concurrency=first-write',
        ];
        yield 'state get in bulk' => [
            static fn(DaprClient $dapr) => $dapr->state->getBulk('s/t', ['a', 'b'], 3, ['zone' => 'w']),
            'POST /v1.0/state/s%2Ft/bulk?metadata.zone=w',
            '{"keys":["a","b"],"parallelism":3}',
        ];
        yield 'state save, with named arguments' => [
            static fn(DaprClient $dapr) => $dapr->state->save(
                's/t',
                first: new StateItem('a', 1),
                second: new StateItem('b', 'v', Consistency::StrongLastWrite, '7', ['ttlInSeconds' => '5']),
                third: new StateItem('c', null, Consistency::StrongFirstWrite),
            ),
            'POST /v1.0/state/s%2Ft',
            '[{"key":"a","value":1},'
                . '{"key":"b","value":"v","etag":"7","options":{"consistency":"strong","concurrency":"first-write"},"metadata":{"ttlInSeconds":"5"}},'
                . '{"key":"c","value":null,"options":{"consistency":"strong","concurrency":"first-write"}}]',
        ];
        yield 'state delete' => [
            static fn(DaprClient $dapr) => $dapr->state->delete('s/t', '0'),
            'DELETE /v1.0/state/s%2Ft/0?consistency=eventual&concurrency=last-write',
        ];
        yield 'state delete of one version' => [
            static fn(DaprClient $dapr) => $dapr->state->delete('s', new StateItem('a/b', null, Consistency::StrongLastWrite, '7', ['zone' => 'w'])),
            'DELETE /v1.0/state/s/a%2Fb?consistency=strong&concurrency=first-write&metadata.zone=w',
            '',
            ['If-Match' => '7'],
        ];
        yield 'state transaction' => [
            static fn(DaprClient $dapr) => $dapr->state->transaction('s/t', [
                'named' => StateTransactionRequest::upsert('a', 42),
                StateTransactionRequest::delete('b', Consistency::EventualLastWrite, '7'),
            ], ['zone' => 1]),
            'POST /v1.0/state/s%2Ft/transaction',
            '{"operations":[{"operation":"upsert","request":{"key":"a","value":42}},'
                . '{"operation":"delete","request":{"key":"b","etag":"7","options":{"consistency":"eventual","concurrency":"first-write"}}}],"metadata":{"zone":"1"}}',
        ];
        yield 'state query' => [
            static fn(DaprClient $dapr) => $dapr->state->query('s/t', ['page' => ['limit' => 5]], ['zone' => 'w']),
            'POST /v1.0-alpha1/state/s%2Ft/query?metadata.zone=w',
            '{"page":{"limit":5}}',
        ];

        $actor = new ActorReference('a/b?%', 'my type');
        $second = new DateInterval('PT1S');
        yield 'actor method' => [
            static fn(DaprClient $dapr) => $dapr->actor->invoke($actor, 'do/it', ['n' => 1]),
            'POST ' . self::ACTOR . '/method/do%2Fit',
            '{"n":1}',
        ];
        yield 'actor method with dots' => [
            static fn(DaprClient $dapr) => $dapr->actor->invoke(new ActorReference('...', 'T'), '...'),
            'POST /v1.0/actors/T/.../method/...',
            'null',
        ];
        yield 'actor state' => [
            static fn(DaprClient $dapr) => $dapr->actor->getStates($actor, ['k/1?']),
            'GET ' . self::ACTOR . '/state/k%2F1%3F',
        ];
        yield 'actor state save' => [
            static function (DaprClient $dapr) use ($actor): void {
                $transaction = new Transaction();
                $transaction->upsert('object', new \stdClass());
                $transaction->upsert('list', []);
                $dapr->actor->saveState($actor, $transaction);
            },
            'POST ' . self::ACTOR . '/state',
            '[{"operation":"upsert","request":{"key":"object","value":{}}},{"operation":"upsert","request":{"key":"list","value":[]}}]',
        ];
        yield 'reminder' => [
            static fn(DaprClient $dapr) => $dapr->actor->createReminder($actor, new Reminder('r/1', $second, null, new DateInterval('PT5S'), 3)),
            'POST ' . self::ACTOR . '/reminders/r%2F1',
            '{"dueTime":"0h0m1s0us","period":"R3\/P0Y0M0DT0H0M5S","data":null}',
        ];
        yield 'reminder delete' => [
            static fn(DaprClient $dapr) => $dapr->actor->deleteReminder($actor, 'r/1'),
            'DELETE ' . self::ACTOR . '/reminders/r%2F1',
        ];
        yield 'timer' => [
            static fn(DaprClient $dapr) => $dapr->actor->createTimer($actor, new Timer('t/1', $second, $second, 'tick', 'x')),
            'POST ' . self::ACTOR . '/timers/t%2F1',
            '{"dueTime":"0h0m1s0us","period":"0h0m1s0us","callback":"tick","data":"x"}',
        ];
        yield 'timer delete' => [
            static fn(DaprClient $dapr) => $dapr->actor->deleteTimer($actor, 't/1'),
            'DELETE ' . self::ACTOR . '/timers/t%2F1',
        ];
    }

    private static function messaging(): iterable
    {
        yield 'publish' => [
            static fn(DaprClient $dapr) => $dapr->pubsub->publish('my/pubsub', 'a/b', ['n' => 1], ['ttlInSeconds' => '5']),
            'POST /v1.0/publish/my%2Fpubsub/a%2Fb?metadata.ttlInSeconds=5',
            '{"n":1}',
        ];
        yield 'publish in bulk' => [
            static fn(DaprClient $dapr) => $dapr->pubsub->publishBulk('my/pubsub', 'a/b', [
                3 => ['entryId' => 'one', 'event' => ['n' => 1], 'contentType' => 'application/x+json', 'metadata' => ['m' => 'v']],
                7 => ['entryId' => 'two', 'event' => null],
            ], ['zone' => 'w']),
            'POST /v1.0/publish/bulk/my%2Fpubsub/a%2Fb?metadata.zone=w',
            '[{"entryId":"one","event":{"n":1},"contentType":"application\/x+json","metadata":{"m":"v"}},'
                . '{"entryId":"two","event":null,"contentType":"application\/json","metadata":{}}]',
        ];
        yield 'invocation' => [
            static fn(DaprClient $dapr) => $dapr->invoke->invoke('app.ns', 'users/a b', ['n' => 1]),
            'POST /v1.0/invoke/app.ns/method/users/a%20b',
            '{"n":1}',
        ];
        yield 'invocation with another HTTP method' => [
            static fn(DaprClient $dapr) => $dapr->invoke->invokeMethod('app', 'list', httpMethod: 'get', headers: ['X-Trace' => 'abc'], query: ['page' => 2]),
            'GET /v1.0/invoke/app/method/list?page=2',
            '',
            ['X-Trace' => 'abc'],
        ];
        yield 'binding' => [
            static fn(DaprClient $dapr) => $dapr->binding->send('a/b', 'create', '{"n":1}', ['key' => 'v']),
            'PUT /v1.0/bindings/a%2Fb',
            '{"data":"{\"n\":1}","metadata":{"key":"v"},"operation":"create"}',
        ];
        yield 'binding without data' => [
            static fn(DaprClient $dapr) => $dapr->binding->send('mail', 'list'),
            'PUT /v1.0/bindings/mail',
            '{"data":null,"metadata":{},"operation":"list"}',
        ];
    }

    private static function workflows(): iterable
    {
        yield 'workflow start' => [
            static fn(DaprClient $dapr) => $dapr->workflow->schedule('Order/1', ['id' => 7], 'a b'),
            'POST /v1.0/workflows/dapr/Order%2F1/start?instanceID=a%20b',
            '{"id":7}',
        ];
        yield 'workflow start without input' => [
            static fn(DaprClient $dapr) => $dapr->workflow->schedule('Order'),
            'POST /v1.0/workflows/dapr/Order/start',
        ];
        yield 'workflow state' => [static fn(DaprClient $dapr) => $dapr->workflow->getState('a/b'), 'GET /v1.0/workflows/dapr/a%2Fb'];
        yield 'workflow event' => [
            static fn(DaprClient $dapr) => $dapr->workflow->raiseEvent('a', 'paid/ok', ['ok' => true]),
            'POST /v1.0/workflows/dapr/a/raiseEvent/paid%2Fok',
            '{"ok":true}',
        ];
        yield 'workflow terminate' => [static fn(DaprClient $dapr) => $dapr->workflow->terminate('a'), 'POST /v1.0/workflows/dapr/a/terminate'];
        yield 'workflow suspend' => [static fn(DaprClient $dapr) => $dapr->workflow->suspend('a'), 'POST /v1.0/workflows/dapr/a/pause'];
        yield 'workflow resume' => [static fn(DaprClient $dapr) => $dapr->workflow->resume('a'), 'POST /v1.0/workflows/dapr/a/resume'];
        yield 'workflow purge' => [static fn(DaprClient $dapr) => $dapr->workflow->purge('a'), 'POST /v1.0/workflows/dapr/a/purge'];
    }

    private static function otherBuildingBlocks(): iterable
    {
        yield 'secret' => [
            static fn(DaprClient $dapr) => $dapr->secret->get('my/store', 'a/b', ['v' => '1']),
            'GET /v1.0/secrets/my%2Fstore/a%2Fb?metadata.v=1',
        ];
        yield 'configuration' => [
            static fn(DaprClient $dapr) => $dapr->configuration->get('my/store', [3 => 'a b', 7 => 2], ['limit' => 5, 'fresh' => true, 'old' => false]),
            'GET /v1.0/configuration/my%2Fstore?key=a%20b&key=2&metadata.limit=5&metadata.fresh=true&metadata.old=false',
        ];
        yield 'configuration subscribe' => [
            static fn(DaprClient $dapr) => $dapr->configuration->subscribe('my/store', ['a b', 'c'], ['fresh' => true, 'old' => false]),
            'GET /v1.0/configuration/my%2Fstore/subscribe?key=a%20b&key=c&metadata.fresh=true&metadata.old=false',
        ];
        yield 'configuration subscribe to all keys' => [
            static fn(DaprClient $dapr) => $dapr->configuration->subscribe('config'),
            'GET /v1.0/configuration/config/subscribe',
        ];
        yield 'configuration unsubscribe' => [
            static fn(DaprClient $dapr) => $dapr->configuration->unsubscribe('my/store', 'sub 1'),
            'GET /v1.0/configuration/my%2Fstore/sub%201/unsubscribe',
        ];
        yield 'lock' => [
            static fn(DaprClient $dapr) => $dapr->lock->lock('my/store', 'res/1', 'me', 60),
            'POST /v1.0-alpha1/lock/my%2Fstore',
            '{"resourceId":"res\/1","lockOwner":"me","expiryInSeconds":60}',
        ];
        yield 'unlock' => [
            static fn(DaprClient $dapr) => $dapr->lock->unlock('my/store', 'res/1', 'me'),
            'POST /v1.0-alpha1/unlock/my%2Fstore',
            '{"resourceId":"res\/1","lockOwner":"me"}',
        ];
        yield 'job' => [
            static fn(DaprClient $dapr) => $dapr->jobs->schedule('a/b', ['n' => 1], '@every 1m', '10s', 5, '1h', false, JobFailurePolicy::constant('5s', 3)),
            'POST /v1.0/jobs/a%2Fb',
            '{"data":{"n":1},"schedule":"@every 1m","dueTime":"10s","repeats":5,"ttl":"1h","overwrite":false,'
                . '"failure_policy":{"constant":{"interval":"5s","maxRetries":3}}}',
        ];
        yield 'job that is dropped when it fails' => [
            static fn(DaprClient $dapr) => $dapr->jobs->schedule('once', dueTime: '10s', failurePolicy: JobFailurePolicy::drop()),
            'POST /v1.0/jobs/once',
            '{"dueTime":"10s","failure_policy":{"drop":{}}}',
        ];
        yield 'job get' => [static fn(DaprClient $dapr) => $dapr->jobs->get('a/b'), 'GET /v1.0/jobs/a%2Fb'];
        yield 'job delete' => [static fn(DaprClient $dapr) => $dapr->jobs->delete('a/b'), 'DELETE /v1.0/jobs/a%2Fb'];
        yield 'metadata' => [static fn(DaprClient $dapr) => $dapr->metadata->get(), 'GET /v1.0/metadata'];
        yield 'metadata set' => [
            static fn(DaprClient $dapr) => $dapr->metadata->set('a/b', '1.2.3'),
            'PUT /v1.0/metadata/a%2Fb',
            '1.2.3',
            ['Content-Type' => 'text/plain'],
        ];
        yield 'health' => [static fn(DaprClient $dapr) => $dapr->sidecar->isHealthy(), 'GET /v1.0/healthz'];
        yield 'readiness' => [static fn(DaprClient $dapr) => $dapr->sidecar->awaitStarted(), 'GET /v1.0/healthz/outbound'];
        yield 'shutdown' => [static fn(DaprClient $dapr) => $dapr->sidecar->shutdown(), 'POST /v1.0/shutdown'];

        $binary = ['Content-Type' => 'application/octet-stream'];
        yield 'encrypt' => [
            static fn(DaprClient $dapr) => $dapr->crypto->encrypt('my/vault', 'key', self::BYTES, 'RSA', 'aes-gcm', 'other'),
            'PUT /v1.0-alpha1/crypto/my%2Fvault/encrypt',
            self::BYTES,
            [
                'dapr-key-name' => 'key',
                'dapr-key-wrap-algorithm' => 'RSA',
                'dapr-data-encryption-cipher' => 'aes-gcm',
                'dapr-decryption-key-name' => 'other',
            ] + $binary,
        ];
        yield 'encrypt without the name of the key' => [
            static fn(DaprClient $dapr) => $dapr->crypto->encrypt('v', 'key', 'x', 'RSA', decryptionKeyName: 'other', omitDecryptionKeyName: true),
            'PUT /v1.0-alpha1/crypto/v/encrypt',
            'x',
            ['dapr-key-name' => 'key', 'dapr-key-wrap-algorithm' => 'RSA', 'dapr-omit-decryption-key-name' => 'true'] + $binary,
        ];
        yield 'decrypt' => [
            static fn(DaprClient $dapr) => $dapr->crypto->decrypt('v', 'key', self::BYTES),
            'PUT /v1.0-alpha1/crypto/v/decrypt',
            self::BYTES,
            ['dapr-key-name' => 'key'] + $binary,
        ];
        yield 'conversation' => [
            static fn(DaprClient $dapr) => $dapr->conversation->converse('my/llm', [['messages' => []]], 'chat', 0.7, true, ['p' => 1], ['retries' => 2], [['type' => 'function']], 'auto', 50, ['type' => 'object']),
            'POST /v1.0-alpha2/conversation/my%2Fllm/converse',
            '{"inputs":[{"messages":[]}],"scrubPii":true,"contextId":"chat","temperature":0.7,"parameters":{"p":1},"metadata":{"retries":"2"},'
                . '"tools":[{"type":"function"}],"toolChoice":"auto","maxTokens":50,"responseFormat":{"type":"object"}}',
        ];
    }

    /**
     * PHP reads `{}` as the same empty array as `[]`, for example in the tools of an MCP server.
     */
    public function testASchemaKeepsItsEmptyObjects(): void
    {
        $schema = '{"type":"object","properties":{"filter":{"type":"object","properties":{},"required":[]},'
            . '"any":{},"tags":{"type":"array","items":{},"default":[]},"either":{"anyOf":[{},{"$ref":"#/$defs/x"}]}},'
            . '"additionalProperties":{},"$defs":{},"dependencies":{},"dependentRequired":{},"required":[]}';
        $sidecar = new FakeSidecar();
        $tools = [['function' => ['name' => 'a', 'parameters' => json_decode($schema, true)]], ['function' => ['name' => 'b', 'parameters' => []]]];
        try {
            $sidecar->client()->conversation->converse('llm', [['messages' => []]], tools: $tools, responseFormat: json_decode($schema, true));
        } catch (\Throwable) { // only the request matters
        }

        $body = $sidecar->requests[0]->body;
        self::assertStringContainsString('"parameters":' . json_encode(json_decode($schema)), $body);
        self::assertStringContainsString('{"name":"b","parameters":{}}', $body);
        self::assertStringContainsString('"responseFormat":' . json_encode(json_decode($schema)), $body);
    }

    private static function alphaStores(): iterable
    {
        $binary = ['Content-Type' => 'application/octet-stream'];
        $file = '/v1.0-alpha1/binarystore/my%20store/dir%2Fa%20%2B%25.bin';
        yield 'file create' => [static fn(DaprClient $dapr) => $dapr->binaryStore->set('my store', 'dir/a +%.bin', self::BYTES), "POST {$file}", self::BYTES, $binary];
        yield 'file overwrite' => [static fn(DaprClient $dapr) => $dapr->binaryStore->set('my store', 'dir/a +%.bin', 'x', true), "PUT {$file}", 'x', $binary];
        yield 'file get' => [static fn(DaprClient $dapr) => $dapr->binaryStore->get('my store', 'dir/a +%.bin'), "GET {$file}"];
        yield 'file delete' => [static fn(DaprClient $dapr) => $dapr->binaryStore->delete('my store', 'dir/a +%.bin'), "DELETE {$file}"];

        $zone = ['zone' => 'a + b'];
        $index = '/v1.0-alpha1/search/s%2F/indexes/a%2Fb';
        yield 'search index create' => [static fn(DaprClient $dapr) => $dapr->search->createIndex('s/', 'a/b', $zone), "POST {$index}", '{"metadata":{"zone":"a + b"}}'];
        yield 'search index get' => [static fn(DaprClient $dapr) => $dapr->search->getIndex('s/', 'a/b', $zone), "GET {$index}?metadata.zone=a%20%2B%20b"];
        yield 'search index list' => [static fn(DaprClient $dapr) => $dapr->search->listIndexes('s/', $zone), 'GET /v1.0-alpha1/search/s%2F/indexes?metadata.zone=a%20%2B%20b'];
        yield 'search index delete' => [static fn(DaprClient $dapr) => $dapr->search->deleteIndex('s/', 'a/b', $zone), "DELETE {$index}?metadata.zone=a%20%2B%20b"];
        // Dapr refuses metadata that is a list, so it must be an object also when it is empty.
        yield 'search write' => [
            static fn(DaprClient $dapr) => $dapr->search->indexDocuments('s/', 'a/b', [], ['mode' => 'x'], $zone),
            "POST {$index}/documents",
            '{"documents":[],"options":{"mode":"x"},"metadata":{"zone":"a + b"}}',
        ];
        yield 'search read' => [
            static fn(DaprClient $dapr) => $dapr->search->getDocuments('s/', 'a/b', ['d'], false),
            "POST {$index}/documents/get",
            '{"ids":["d"],"includeContent":false,"metadata":{}}',
        ];
        yield 'search delete' => [
            static fn(DaprClient $dapr) => $dapr->search->deleteDocuments('s/', 'a/b', ['d'], ['mode' => 'x']),
            "POST {$index}/documents/delete",
            '{"ids":["d"],"options":{"mode":"x"},"metadata":{}}',
        ];
        yield 'search' => [static fn(DaprClient $dapr) => $dapr->search->search('s/', 'a/b'), "POST {$index}/query", '{"metadata":{}}'];
        yield 'search with a query' => [
            static fn(DaprClient $dapr) => $dapr->search->search('s/', 'a/b', ['text' => 'hi', 'filter' => [], 'sort' => [['field' => 't']]], $zone),
            "POST {$index}/query",
            '{"query":{"text":"hi","filter":{},"sort":[{"field":"t"}]},"metadata":{"zone":"a + b"}}',
        ];

        $collection = '/v1.0-alpha1/vector/s%2F/collections/a%2Fb';
        yield 'vector collection create' => [
            static fn(DaprClient $dapr) => $dapr->vector->createCollection('s/', 'a/b', 3, 'COSINE'),
            "POST {$collection}",
            '{"dimensions":3,"metric":"COSINE","metadata":{}}',
        ];
        yield 'vector collection get' => [static fn(DaprClient $dapr) => $dapr->vector->getCollection('s/', 'a/b', $zone), "GET {$collection}?metadata.zone=a%20%2B%20b"];
        yield 'vector collection list' => [static fn(DaprClient $dapr) => $dapr->vector->listCollections('s/', $zone), 'GET /v1.0-alpha1/vector/s%2F/collections?metadata.zone=a%20%2B%20b'];
        yield 'vector collection delete' => [static fn(DaprClient $dapr) => $dapr->vector->deleteCollection('s/', 'a/b', $zone), "DELETE {$collection}?metadata.zone=a%20%2B%20b"];
        yield 'vector write' => [
            static fn(DaprClient $dapr) => $dapr->vector->upsertVectors('s/', 'a/b', [new VectorRecord('x', [1, 0.5], "\x00\xFF\x80", ['n' => ['k' => true]])], ['mode' => 'x']),
            "POST {$collection}/vectors",
            '{"records":[{"id":"x","values":[1,0.5],"payload":"AP+A","metadata":{"n":{"k":true}}}],"options":{"mode":"x"},"metadata":{}}',
        ];
        yield 'vector read' => [
            static fn(DaprClient $dapr) => $dapr->vector->getVectors('s/', 'a/b', ['x'], true),
            "POST {$collection}/vectors/get",
            '{"ids":["x"],"includeValues":true,"metadata":{}}',
        ];
        yield 'vector delete' => [
            static fn(DaprClient $dapr) => $dapr->vector->deleteVectors('s/', 'a/b', ['x'], ['mode' => 'x']),
            "POST {$collection}/vectors/delete",
            '{"ids":["x"],"options":{"mode":"x"},"metadata":{}}',
        ];
        yield 'vector query' => [
            static fn(DaprClient $dapr) => $dapr->vector->queryVectors('s/', 'a/b', ['vector' => ['values' => [0.1]], 'filter' => []]),
            "POST {$collection}/query",
            '{"query":{"vector":{"values":[0.1]},"filter":{}},"metadata":{}}',
        ];
        yield 'vector queries in a batch' => [
            static fn(DaprClient $dapr) => $dapr->vector->batchQueryVectors('s/', 'a/b', [['byId' => 'x', 'filter' => []], []]),
            "POST {$collection}/batch-query",
            '{"queries":[{"byId":"x","filter":{}},{}],"metadata":{}}',
        ];
    }

    /**
     * @param Closure(DaprClient): mixed $call
     * @param array<string, string> $headers
     */
    #[DataProvider('operations')]
    public function testAnOperationSendsItsRequestAndLetsOtherTasksGoOn(Closure $call, string $request, string $body = '', array $headers = []): void
    {
        $sidecar = $this->sidecar();
        $transport = new class($sidecar) implements PollableTransport {
            /** @var list<array{string, string, array<string, mixed>}> */
            public array $sent = [];

            public function __construct(
                private readonly VirtualSidecar $sidecar,
            ) {}

            #[\Override]
            public function isPolled(): bool
            {
                return true;
            }

            #[\Override]
            public function request(string $method, string $path, array $options = []): PromiseInterface
            {
                $query = $options['query'] ?? '';
                $query = is_array($query) ? http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $query;
                $this->sent[] = ["{$method} {$path}" . ($query === '' ? '' : "?{$query}"), (string) ($options['body'] ?? ''), $options['headers'] ?? []];

                return $this->sidecar->request($method, $path, $options);
            }
        };
        $dapr = DaprClient::over($transport);

        Concurrent::all(static fn() => $call($dapr), static fn() => $call($dapr));

        self::assertCount(2, $transport->sent);
        self::assertSame([$request, $body], array_slice($transport->sent[0], 0, 2));
        self::assertEquals($headers, array_diff($transport->sent[0][2], ['application/json'])); // the default
        self::assertSame([3, 0], [$sidecar->now, $sidecar->blockingWaits], 'Two calls of 3 ticks each take 3 ticks together');
    }

    public function testAFailingSiblingCancelsACallWithoutWaitingForIt(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1], ['bad'], defaultLatency: 9);
        Scheduler::get()->attach($sidecar);
        $state = DaprClient::over($sidecar)->state;

        try {
            Concurrent::all(static fn() => $state->get('s', 'slow'), static fn() => $state->get('s', 'bad'));
            self::fail('Expected the failure of the sibling');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertSame([1, 1, 0], [$sidecar->cancelled, $sidecar->now, Scheduler::get()->liveTasks()]);
    }

    /** @return iterable<string, array{Closure(DaprClient, string): mixed}> */
    public static function names(): iterable
    {
        yield 'state store' => [static fn(DaprClient $dapr, string $name) => $dapr->state->get($name, 'key')];
        yield 'state key' => [static fn(DaprClient $dapr, string $name) => $dapr->state->get('store', $name)];
        yield 'saved key' => [static fn(DaprClient $dapr, string $name) => $dapr->state->save('store', new StateItem($name, 1))];
        yield 'second deleted key' => [static fn(DaprClient $dapr, string $name) => $dapr->state->delete('store', 'a', $name)];
        yield 'second key of a bulk read' => [static fn(DaprClient $dapr, string $name) => $dapr->state->getBulk('store', ['a', $name])];
        yield 'key in a transaction' => [static fn(DaprClient $dapr, string $name) => $dapr->state->transaction('store', [StateTransactionRequest::delete($name)])];
        yield 'actor type' => [static fn(DaprClient $dapr, string $name) => $dapr->actor->invoke(new ActorReference('id', $name), 'read')];
        yield 'actor ID' => [static fn(DaprClient $dapr, string $name) => $dapr->actor->invoke(new ActorReference($name, 'T'), 'read')];
        yield 'actor method' => [static fn(DaprClient $dapr, string $name) => $dapr->actor->invoke(new ActorReference('id', 'T'), $name)];
        yield 'secret store' => [static fn(DaprClient $dapr, string $name) => $dapr->secret->get($name, 'key')];
        yield 'secret' => [static fn(DaprClient $dapr, string $name) => $dapr->secret->get('store', $name)];
        yield 'pubsub' => [static fn(DaprClient $dapr, string $name) => $dapr->pubsub->publish($name, 'topic', 1)];
        yield 'topic' => [static fn(DaprClient $dapr, string $name) => $dapr->pubsub->publish('pubsub', $name, 1)];
        yield 'search store' => [static fn(DaprClient $dapr, string $name) => $dapr->search->deleteIndex($name, 'index')];
        yield 'vector collection' => [static fn(DaprClient $dapr, string $name) => $dapr->vector->deleteCollection('store', $name)];
        yield 'file' => [static fn(DaprClient $dapr, string $name) => $dapr->binaryStore->delete('store', $name)];
        yield 'workflow instance' => [static fn(DaprClient $dapr, string $name) => $dapr->workflow->purge($name)];
        yield 'ID of a new workflow instance' => [static fn(DaprClient $dapr, string $name) => $dapr->workflow->schedule('wf', instanceId: $name)];
        yield 'invoked app' => [static fn(DaprClient $dapr, string $name) => $dapr->invoke->invoke($name, 'read')];
        yield 'invoked method' => [static fn(DaprClient $dapr, string $name) => $dapr->invoke->invoke('app', $name)];
        yield 'invoked method that leaves its path' => [static fn(DaprClient $dapr) => $dapr->invoke->invoke('app', 'x/../../state')];
    }

    /** @param Closure(DaprClient, string): mixed $call */
    #[DataProvider('names')]
    public function testANameThatWouldChangeThePathIsRefusedBeforeAnythingIsSent(Closure $call): void
    {
        $transport = new MockTransport(array_fill(0, 3, new Response(204)));
        $refused = [];
        foreach (['', '.', '..'] as $name) {
            try {
                $call(DaprClient::over($transport), $name);
            } catch (InvalidArgumentException) {
                $refused[] = $name;
            }
        }

        self::assertSame(['', '.', '..'], $refused);
        self::assertSame([], $transport->history);
    }

    private function sidecar(): VirtualSidecar
    {
        $sidecar = new VirtualSidecar(defaultLatency: 3, answers: static fn(string $path): ?array => match (true) {
            preg_match('#/actors/[^/]+/[^/]+/state$#', $path) === 1, str_ends_with($path, '/shutdown') => [204, ''],
            str_ends_with($path, '/state/s%2Ft/bulk') => [200, '[]'],
            default => null,
        });
        Scheduler::get()->attach($sidecar);

        return $sidecar;
    }
}
