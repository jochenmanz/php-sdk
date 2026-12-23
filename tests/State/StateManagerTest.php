<?php

namespace Dapr\Tests\State;

use Closure;
use Dapr\Client\SortOrder;
use Dapr\Client\StateQuery;
use Dapr\Client\StateQueryFilter;
use Dapr\Client\StateQueryPagination;
use Dapr\Client\StateQueryResponse;
use Dapr\Client\StateQueryResult;
use Dapr\Client\StateQuerySort;
use Dapr\Consistency\Consistency;
use Dapr\State\Attributes\StateStore;
use Dapr\State\StateItem;
use Dapr\State\StateManager;
use Dapr\Exceptions\DeleteStateFailure;
use Dapr\Exceptions\SaveStateFailure;
use Dapr\Exceptions\StaleObjectEtags;
use Dapr\Tests\DaprTests;
use DI\DependencyException;
use DI\NotFoundException;
use Dapr\Tests\Fixtures\TestState;
use GuzzleHttp\Psr7\Response;
use Dapr\Client\Handlers\StateHandler;
use LogicException;

class StateManagerTest extends DaprTests
{
    public function testLoadObject()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                           [
                               ['key' => 'with_initial'],
                               ['key' => 'without_initial'],
                               ['key' => 'complex'],
                           ]
                       )
                ),
                new Response(
                    200, body: json_encode(
                           [
                               ['key' => 'ok_with_initial', 'data' => 'hello world', 'etag' => 1],
                               ['key' => 'ok_without_initial'],
                               ['key' => 'ok_complex'],
                           ]
                       )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $state = $this->resolve(TestState::class);
        $stateManager = new StateManager($handler);
        $stateManager->loadObject($state, metadata: ['test' => 'meta']);
        $this->assertSame('initial', $state->with_initial);

        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/state/store/bulk', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    'keys' => ['with_initial', 'without_initial', 'complex'],
                    'parallelism' => 10,
                ]
            ),
            $request
        );
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestQueryString('metadata.test=meta', $request);

        $state = $this->resolve(TestState::class);
        $stateManager->loadObject($state, 'ok_');
        $this->assertSame('hello world', $state->with_initial);

        $request = $stack->history[1]['request'];
        $this->assertRequestUri('/v1.0/state/store/bulk', $request);
        $this->assertRequestQueryString('', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    'keys' => ['ok_with_initial', 'ok_without_initial', 'ok_complex'],
                    'parallelism' => 10,
                ]
            ),
            $request
        );
    }

    public function testLoadState()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(200, headers: ['Etag' => ['abc']], body: '"data"'),
                new Response(204, body: '1')
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);
        $data = $stateManager->get('store', 'a-key', defaultValue: 1, metadata: ['test' => 'meta']);
        $this->assertEquals(
            new StateItem('a-key', 'data', null, 'abc', ['test' => 'meta']),
            $data
        );
        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('metadata.test=meta', $request);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/state/store/a-key', $request);
        $this->assertRequestBody('', $request);

        $this->assertEquals(
            new StateItem('a-key', 1, null, null, ['test' => 'meta']),
            $stateManager->get('store', 'a-key', defaultValue: 1, metadata: ['test' => 'meta'])
        );
        $request = $stack->history[1]['request'];
        $this->assertRequestQueryString('metadata.test=meta', $request);
        $this->assertRequestUri('/v1.0/state/store/a-key', $request);
        $this->assertRequestBody('', $request);
    }

    public function testSaveObject()
    {
        $state = $this->resolve(TestState::class);
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                           [
                               ['key' => 'with_initial', 'data' => 'initial', 'etag' => 24],
                               ['key' => 'without_initial'],
                               ['key' => 'complex'],
                           ]
                       )
                ),
                new Response(204)
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $stateManager->loadObject($state);

        $request = $stack->history[0]['request'];
        $this->assertRequestBody(
            json_encode(
                [
                    'keys' => ['with_initial', 'without_initial', 'complex'],
                    'parallelism' => 10,
                ]
            ),
            $request
        );
        $this->assertRequestUri('/v1.0/state/store/bulk', $request);

        $stateManager->saveObject($state);
        $request = $stack->history[1]['request'];
        $this->assertRequestUri('/v1.0/state/store', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    [
                        'key' => 'with_initial',
                        'value' => 'initial',
                        'etag' => '24',
                        'options' => [
                            'consistency' => 'eventual',
                            'concurrency' => 'first-write',
                        ],
                    ],
                    [
                        'key' => 'without_initial',
                        'value' => null,
                        'options' => ['consistency' => 'eventual', 'concurrency' => 'last-write'],
                    ],
                    [
                        'key' => 'complex',
                        'value' => null,
                        'options' => ['consistency' => 'eventual', 'concurrency' => 'last-write'],
                    ],
                ]
            ),
            $request
        );
    }

    public function testSaveSate()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(200)
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);
        $stateManager->save(
            'store',
            new StateItem('a-key', 'a-value', Consistency::StrongLastWrite, '123', ['ok' => 'test'])
        );
        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/state/store', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    [
                        'key' => 'a-key',
                        'value' => 'a-value',
                        'etag' => '123',
                        'options' => [
                            'consistency' => 'strong',
                            'concurrency' => 'first-write',
                        ],
                        'metadata' => [
                            'ok' => 'test',
                        ],
                    ],
                ]
            ),
            $request
        );
    }

    public function testNotAbleToLoadState()
    {
        $state = new class {
            public $never;
        };
        $stateManager = $this->resolve(StateManager::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Tried to load state without a Dapr\State\Attributes\StateStore attribute');

        $stateManager->loadObject($state);
    }

    public function testSetToNull()
    {
        $state = new #[StateStore('store', Consistency::StrongFirstWrite)] class {
            public $null = 1;
        };
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                           [
                               ['key' => 'null', 'etag' => 1, 'data' => null],
                           ]
                       )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);
        $stateManager->loadObject($state, parallelism: 12);

        $request = $stack->history[0]['request'];
        $this->assertRequestBody(
            json_encode(
                [
                    'keys' => ['null'],
                    'parallelism' => 12,
                ]
            ),
            $request
        );
        $this->assertRequestUri('/v1.0/state/store/bulk', $request);
    }

    public function testDeleteState()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(204)
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);
        $stateManager->deleteKeys('store', ['key1']);
        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/state/store/key1', $request);
        $this->assertRequestMethod('DELETE', $request);
    }

    public function testSaveBulkStateSucceedsOn200(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = $this->getNewStateHandler($stack->client);
        $item = new \Dapr\State\StateItem('key', 'value');
        $handler->save('store', $item);
        $this->assertCount(1, $stack->history);
    }

    public function testAnItemWithANewValueKeepsEverythingElse(): void
    {
        $item = new StateItem('a', 1, Consistency::StrongFirstWrite, '5', ['ttlInSeconds' => 60]);

        $this->assertEquals(
            new StateItem('a', 2, Consistency::StrongFirstWrite, '5', ['ttlInSeconds' => 60]),
            $item->withValue(2),
        );
        $this->assertSame(1, $item->value);
    }

    public function testSaveSendsEveryItemInOneRequest(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->save('store', new StateItem('a', 1), new StateItem('b', 2));

        $this->assertCount(1, $stack->history);
        $this->assertRequestBody('[{"key":"a","value":1},{"key":"b","value":2}]', $stack->history[0]['request']);
    }

    public function testSaveWithNamedOrAssociativeItemsStillSendsAJsonArray(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->save('store', first: new StateItem('a', 1), second: new StateItem('b', 2));

        $this->assertRequestBody('[{"key":"a","value":1},{"key":"b","value":2}]', $stack->history[0]['request']);
    }

    public function testGetStateReturnsNullForMissingKey(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $item = $handler->get('store', 'missing');

        $this->assertInstanceOf(StateItem::class, $item);
        $this->assertSame('missing', $item->key);
        $this->assertNull($item->value);
        $this->assertNull($item->etag);
    }

    public function testDeleteStateThrowsOnError(): void
    {
        $stack = $this->getHttpClientStack([new Response(500, body: '{"errorCode":"ERR_STATE_DELETE"}')]);
        $handler = $this->getNewStateHandler($stack->client);

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->delete('store', 'key');
    }

    public function testTryDeleteStateSendsEtagAndMetadata(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->delete('store', new \Dapr\Client\DeleteTransactionRequest('key', '7', ['partitionKey' => 'p']));

        $request = $stack->history[0]['request'];
        $this->assertRequestHasHeaders(['If-Match' => '7'], $request);
        $this->assertRequestQueryString('consistency=eventual&concurrency=first-write&metadata.partitionKey=p', $request);
    }

    public function testTransactionReindexesOperationsAndOmitsEmptyMetadata(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->transaction('store', ['operation-name' => new \Dapr\Client\UpsertTransactionRequest('k', 42)]);

        $this->assertRequestBody(
            json_encode(['operations' => [['operation' => 'upsert', 'request' => ['key' => 'k', 'value' => 42]]]]),
            $stack->history[0]['request'],
        );
    }

    public function testStateWriteRequiresASuccessStatus(): void
    {
        $stack = $this->getHttpClientStack([new Response(302)]);
        $handler = $this->getNewStateHandler($stack->client);

        try {
            $handler->save('store', new StateItem('key', 'value'));
            self::fail('The sidecar did not confirm the state write.');
        } catch (\Dapr\Exceptions\DaprException $failure) {
            self::assertSame(302, $failure->getStatusCode());
        }
    }

    public function testObjectStateIgnoresUnrequestedRowsAndStaticProperties(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '[{"key":"prefix-value","data":"loaded","etag":"tag"},{"key":"prefix-shared","data":"remote"},{"key":"other","error":"unrequested"}]'),
            new Response(204),
        ]);
        $manager = new StateManager($this->getNewStateHandler($stack->client));
        $object = new #[StateStore('store')] class {
            public static string $shared = 'global';
            public string $value = '';
        };

        $manager->loadObject($object, prefix: 'prefix-');
        $manager->saveObject($object, prefix: 'prefix-');

        self::assertSame('loaded', $object->value);
        self::assertSame('global', $object::$shared);
        self::assertSame(['prefix-value'], array_column(json_decode(
            (string) $stack->history[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR,
        ), 'key'));
        self::assertSame(['value' => 'tag'], $manager->getEtagsForObject($object));
    }

    public function testAnEtagIsOnlySentForTheKeyItWasLoadedFrom(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '[{"key":"source_value","data":"loaded","etag":"source-etag"}]'),
            new Response(204),
            new Response(204),
        ]);
        $manager = new StateManager($this->getNewStateHandler($stack->client));
        $object = new #[StateStore('store')] class {
            public string $value = '';
        };
        $manager->loadObject($object, prefix: 'source_');

        $manager->saveObject($object, prefix: 'destination_');
        $manager->saveObject($object, prefix: 'source_');

        $sent = static fn(int $call): array => json_decode(
            (string) $stack->history[$call]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR,
        )[0];
        self::assertSame('destination_value', $sent(1)['key']);
        self::assertArrayNotHasKey('etag', $sent(1));
        self::assertSame('source-etag', $sent(2)['etag']);
    }

    public function testFailedBulkLoadPreservesPropertiesAndEtags(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '[{"key":"with_initial","data":"previous","etag":"old-tag"}]'),
            new Response(200, body: '[{"key":"with_initial","data":"fresh","etag":"new-tag"},{"key":"without_initial","error":"unavailable"}]'),
        ]);
        $manager = new StateManager($this->getNewStateHandler($stack->client));
        $state = $this->resolve(TestState::class);
        $manager->loadObject($state);

        try {
            $manager->loadObject($state);
            self::fail('The bulk load should reject the failed item.');
        } catch (\Dapr\Exceptions\DaprException $error) {
            self::assertStringContainsString('unavailable', $error->getMessage());
        }

        self::assertSame('previous', $state->with_initial);
        self::assertSame(['with_initial' => 'old-tag'], $manager->getEtagsForObject($state));
    }

    public function testSaveSendsExplicitOptionsWithoutAnEtag(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);
        $handler->save('store', new StateItem('key', 'value', Consistency::StrongFirstWrite));

        $this->assertRequestBody(
            '[{"key":"key","value":"value","options":{"consistency":"strong","concurrency":"first-write"}}]',
            $stack->history[0]['request'],
        );
    }

    public function testStateManagerSaveStateWithoutEtag(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $stateManager = new StateManager($this->getNewStateHandler($stack->client));

        $stateManager->save('store', new StateItem('key', 'value'));

        $this->assertRequestBody(json_encode([['key' => 'key', 'value' => 'value']]), $stack->history[0]['request']);
    }

    public function testStateStoreAttributeIsInherited(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '[]')]);
        $state = new class(new StateManager($this->getNewStateHandler($stack->client)), new \Psr\Log\NullLogger()) extends TestState {};

        $state->begin();

        $this->assertRequestUri('/v1.0/state/store/bulk', $stack->history[0]['request']);
    }

    public function testSaveBulkStateSucceedsOn204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewStateHandler($stack->client);
        $item = new \Dapr\State\StateItem('key', 'value');
        $handler->save('store', $item);
        $this->assertCount(1, $stack->history);
    }

    public function testSaveBulkStateThrowsOnError(): void
    {
        $stack = $this->getHttpClientStack([new Response(500)]);
        $handler = $this->getNewStateHandler($stack->client);
        $item = new \Dapr\State\StateItem('key', 'value');

        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->save('store', $item);
    }

    public function testWritesThrowEtagConflictOnlyOnAConflictStatus(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(409, body: '{"errorCode":"ERR_STATE_SAVE","message":"possible etag mismatch"}'),
            new Response(409),
            new Response(500, body: '{"errorCode":"ERR_STATE_SAVE","message":"store down"}'),
        ]);
        $handler = $this->getNewStateHandler($stack->client);

        $writes = [
            static fn() => $handler->save('store', new StateItem('k', 'v', etag: 'old')),
            static fn() => $handler->delete('store', new \Dapr\Client\DeleteTransactionRequest('k', 'old')),
        ];
        foreach ($writes as $write) {
            try {
                $write();
                self::fail('A conflicting write was accepted.');
            } catch (\Dapr\Exceptions\EtagConflict $conflict) {
                self::assertSame(409, $conflict->getStatusCode());
            }
        }
        try {
            $writes[0]();
            self::fail('A failing write was accepted.');
        } catch (\Dapr\Exceptions\DaprException $failure) {
            self::assertNotInstanceOf(\Dapr\Exceptions\EtagConflict::class, $failure);
            self::assertSame('ERR_STATE_SAVE: store down', $failure->getMessage());
        }
    }

    public function testLoadIntRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'count', 'data' => 42, 'etag' => '1'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertSame(42, $state->count);
        $this->assertIsInt($state->count);
    }

    public function testLoadBoolRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'flag', 'data' => true, 'etag' => '1'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertTrue($state->flag);
        $this->assertIsBool($state->flag);
    }

    public function testLoadArrayRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'items', 'data' => [1, 2, 'three'], 'etag' => '1'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertSame([1, 2, 'three'], $state->items);
        $this->assertIsArray($state->items);
    }

    public function testLoadObjectRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'obj', 'data' => ['foo' => 'bar'], 'etag' => '1'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertInstanceOf(\Dapr\Tests\Fixtures\TestObj::class, $state->obj);
        $this->assertSame('bar', $state->obj->foo);
    }

    public function testSaveStateWithStaleEtagThrows(): void
    {
        $stack = $this->getHttpClientStack([new Response(412)]);
        $stateManager = new StateManager($this->getNewStateHandler($stack->client));

        $this->expectException(SaveStateFailure::class);
        $stateManager->save('store', new StateItem('key', 'value', etag: 'stale'));
    }

    public function testDeleteKeysThrowsWhenPersistenceFails(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(500)]);
        $stateManager = new StateManager($this->getNewStateHandler($stack->client));

        $this->expectException(DeleteStateFailure::class);
        $this->expectExceptionMessage("'second'");
        $stateManager->deleteKeys('store', ['first', 'second', 'third']);
    }

    public function testSaveObjectThrowsWhenBulkSaveFails(): void
    {
        $stack = $this->getHttpClientStack([new Response(500)]);
        $stateManager = new StateManager($this->getNewStateHandler($stack->client));

        $this->expectException(SaveStateFailure::class);
        $stateManager->saveObject($this->resolve(TestState::class));
    }

    public function testSaveObjectPrefersExplicitConsistencyOverAttribute(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([['key' => 'with_initial', 'data' => 'initial', 'etag' => 24]])),
            new Response(204),
        ]);
        $stateManager = new StateManager($this->getNewStateHandler($stack->client));
        $state = $this->resolve(TestState::class);
        $stateManager->loadObject($state);

        $stateManager->saveObject($state, consistency: Consistency::StrongFirstWrite);

        $saved = json_decode($stack->history[1]['request']->getBody()->getContents(), true);
        $this->assertSame(['consistency' => 'strong', 'concurrency' => 'first-write'], $saved[0]['options']);
    }

    public function testPrefixedTransactionCommitsUnderPrefixedKeysWithBareNameEtags(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                ['key' => 'p_with_initial', 'data' => 'initial', 'etag' => 'e1'],
                ['key' => 'p_without_initial', 'data' => 'old', 'etag' => 'e2'],
            ])),
            new Response(204),
        ]);
        $state = new TestState(new StateManager($this->getNewStateHandler($stack->client)), new \Psr\Log\NullLogger());

        $state->begin(prefix: 'p_');
        $state->with_initial = 'changed';
        unset($state->without_initial);
        $state->commit();

        $this->assertSame(
            json_encode(['operations' => [
                [
                    'operation' => 'upsert',
                    'request' => [
                        'key' => 'p_with_initial',
                        'value' => 'changed',
                        'etag' => 'e1',
                        'options' => ['consistency' => 'eventual', 'concurrency' => 'first-write'],
                    ],
                ],
                [
                    'operation' => 'delete',
                    'request' => [
                        'key' => 'p_without_initial',
                        'etag' => 'e2',
                        'options' => ['consistency' => 'eventual', 'concurrency' => 'first-write'],
                    ],
                ],
            ]]),
            $stack->history[1]['request']->getBody()->getContents(),
        );
    }

    public function testStateQuery(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'results' => [['key' => 'item1', 'data' => 'value1']],
                'token' => 'next-page',
            ])),
        ]);
        $handler = $this->getNewStateHandler($stack->client);

        $result = $handler->query('store', [
            'filter' => ['EQ' => ['key' => 'value']],
            'page' => ['limit' => 10],
        ]);

        $this->assertCount(1, $result->results);
        $this->assertSame('value1', $result->results[0]->value);
        $this->assertSame('next-page', $result->token);

        $request = $stack->history[0]['request'];
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0-alpha1/state/store/query', $request);
        $this->assertRequestBody(
            json_encode(['filter' => ['EQ' => ['key' => 'value']], 'page' => ['limit' => 10]]),
            $request,
        );
    }

    public function testStateQueryWithMetadata(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode(['results' => []])),
        ]);
        $handler = $this->getNewStateHandler($stack->client);

        $handler->query('store', ['page' => ['limit' => 5]], metadata: ['zone' => 'east']);

        $request = $stack->history[0]['request'];
        $this->assertRequestQueryString('metadata.zone=east', $request);
    }

    public function testLoadMixedTypesRoundTrip()
    {
        $stack = $this->getHttpClientStack(
            [
                new Response(
                    200, body: json_encode(
                        [
                            ['key' => 'count', 'data' => 99, 'etag' => '1'],
                            ['key' => 'flag', 'data' => false, 'etag' => '2'],
                            ['key' => 'items', 'data' => ['a', 'b'], 'etag' => '3'],
                            ['key' => 'obj', 'data' => ['foo' => 'baz'], 'etag' => '4'],
                        ]
                    )
                )
            ]
        );
        $handler = $this->getNewStateHandler($stack->client);
        $stateManager = new StateManager($handler);

        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);
        $stateManager->loadObject($state);

        $this->assertSame(99, $state->count);
        $this->assertIsInt($state->count);
        $this->assertFalse($state->flag);
        $this->assertIsBool($state->flag);
        $this->assertSame(['a', 'b'], $state->items);
        $this->assertIsArray($state->items);
        $this->assertInstanceOf(\Dapr\Tests\Fixtures\TestObj::class, $state->obj);
        $this->assertSame('baz', $state->obj->foo);
    }

    public function testLoadObjectAssignsPersistedNullValues(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                ['key' => 'optional', 'data' => null, 'etag' => 'null-etag'],
            ])),
        ]);
        $stateManager = new StateManager($this->getNewStateHandler($stack->client));
        $state = $this->make(\Dapr\Tests\Fixtures\TypedTestState::class);

        $stateManager->loadObject($state);

        self::assertNull($state->optional);
        self::assertSame('null-etag', $stateManager->getEtagsForObject($state)['optional']);
    }

    public function testStateQueryWithTypedObject(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: json_encode([
                'results' => [
                    ['key' => 'item1', 'data' => ['name' => 'test'], 'etag' => 'abc'],
                ],
                'token' => 'next-token',
            ])),
        ]);
        $handler = $this->getNewStateHandler($stack->client);

        $query = new StateQuery(
            filter: StateQueryFilter::equals('status', 'active'),
            sort: [new StateQuerySort(key: 'date', order: SortOrder::Descending)],
            page: new StateQueryPagination(limit: 10),
        );

        $result = $handler->query('store', $query);

        $this->assertInstanceOf(StateQueryResponse::class, $result);
        $this->assertCount(1, $result->results);
        $this->assertSame('item1', $result->results[0]->key);
        $this->assertSame(['name' => 'test'], $result->results[0]->value);
        $this->assertSame('abc', $result->results[0]->etag);
        $this->assertNull($result->results[0]->error);
        $this->assertSame('next-token', $result->token);
    }

    public function testStateQueryJsonSerialization(): void
    {
        $query = new StateQuery(
            filter: StateQueryFilter::equals('status', 'active'),
            sort: [new StateQuerySort(key: 'date', order: SortOrder::Descending)],
            page: new StateQueryPagination(limit: 10, token: 'page-2'),
        );

        $encoded = json_encode($query);
        $expected = json_encode([
            'filter' => ['EQ' => ['status' => 'active']],
            'sort' => [['key' => 'date', 'order' => 'DESC']],
            'page' => ['limit' => 10, 'token' => 'page-2'],
        ]);

        $this->assertJsonStringEqualsJsonString($expected, $encoded);
    }

    public function testSecondFirstWriteSaveFailsFastWithoutARequest(): void
    {
        $stack = $this->loadedObjectStack([new Response(204)]);
        [$manager, $state] = $this->loadedObject($stack);
        $manager->saveObject($state, consistency: Consistency::StrongFirstWrite);

        try {
            $manager->saveObject($state, consistency: Consistency::StrongFirstWrite);
            self::fail('The ETags were spent by the first save');
        } catch (StaleObjectEtags $stale) {
            self::assertInstanceOf(SaveStateFailure::class, $stale, 'existing catch blocks still match');
            self::assertStringContainsString('loadObject()', $stale->getMessage());
        }

        self::assertCount(2, $stack->history, 'one load and one save: the second save never reached the sidecar');
    }

    public function testExplicitLastWriteSavesWithoutEtags(): void
    {
        $stack = $this->loadedObjectStack([new Response(204), new Response(204)]);
        [$manager, $state] = $this->loadedObject($stack);

        $manager->saveObject($state, consistency: Consistency::StrongLastWrite);
        $manager->saveObject($state, consistency: Consistency::StrongLastWrite);

        self::assertCount(3, $stack->history);
        foreach ([1, 2] as $index) {
            $saved = json_decode((string) $stack->history[$index]['request']->getBody(), true);
            self::assertArrayNotHasKey('etag', $saved[0]);
            self::assertSame('last-write', $saved[0]['options']['concurrency']);
        }
    }

    public function testReloadAfterSaveRearmsTheEtags(): void
    {
        $stack = $this->loadedObjectStack([new Response(204), $this->loadResponse('25'), new Response(204)]);
        [$manager, $state] = $this->loadedObject($stack);
        $manager->saveObject($state, consistency: Consistency::StrongFirstWrite);

        $manager->loadObject($state);
        $manager->saveObject($state, consistency: Consistency::StrongFirstWrite);

        $saved = json_decode((string) $stack->history[3]['request']->getBody(), true);
        self::assertSame('25', $saved[0]['etag']);
    }

    public function testFailedSaveKeepsTheEtagsUsable(): void
    {
        $stack = $this->loadedObjectStack([new Response(500), new Response(204)]);
        [$manager, $state] = $this->loadedObject($stack);

        try {
            $manager->saveObject($state, consistency: Consistency::StrongFirstWrite);
            self::fail('The sidecar rejected the save');
        } catch (SaveStateFailure) {
        }
        $manager->saveObject($state, consistency: Consistency::StrongFirstWrite);

        self::assertCount(3, $stack->history, 'the retry reached the sidecar with the ETags still valid');
    }

    /**
     * @param list<Response> $afterLoad
     */
    private function loadedObjectStack(array $afterLoad): \Dapr\Tests\Mocks\MockedHttpClientContainer
    {
        return $this->getHttpClientStack([$this->loadResponse('24'), ...$afterLoad]);
    }

    private function loadResponse(string $etag): Response
    {
        return new Response(200, body: json_encode([['key' => 'with_initial', 'data' => 'initial', 'etag' => $etag]]));
    }

    /**
     * @return array{StateManager, TestState}
     */
    private function loadedObject(\Dapr\Tests\Mocks\MockedHttpClientContainer $stack): array
    {
        $manager = new StateManager($this->getNewStateHandler($stack->client));
        $state = $this->resolve(TestState::class);
        $manager->loadObject($state);

        return [$manager, $state];
    }

    public function testStateQueryFilterSerialization(): void
    {
        $filter = StateQueryFilter::anyOf(
            StateQueryFilter::equals('person.org', 'Dev Ops'),
            StateQueryFilter::allOf(
                StateQueryFilter::equals('person.org', 'Finance'),
                StateQueryFilter::in('state', ['CA', 'WA']),
            ),
        );

        self::assertSame(
            '{"OR":[{"EQ":{"person.org":"Dev Ops"}},'
            . '{"AND":[{"EQ":{"person.org":"Finance"}},{"IN":{"state":["CA","WA"]}}]}]}',
            json_encode($filter, JSON_THROW_ON_ERROR),
        );
        self::assertSame('{}', json_encode(new StateQuery(), JSON_THROW_ON_ERROR));
    }

    public function testBulkKeysRetainLookupIdentity(): void
    {
        $stack = $this->getHttpClientStack([new Response(
            200,
            body: '[{"key":"123","data":null,"etag":"e"},{"key":"name"},{"key":"bad","error":"timeout"}]',
        )]);
        $result = new StateHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client))->getBulk('store', ['123', 'name', 'bad']);
        self::assertEquals(new \Dapr\Client\BulkStateItem('123', null, 'e', true), $result['123']);
        self::assertEquals(new \Dapr\Client\BulkStateItem('name'), $result['name']);
        self::assertSame('timeout', $result['bad']->error);
        self::assertFalse($result['bad']->found);
    }

    public function testDeleteStateDeletesEveryKeyWithItsEtag(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);

        new StateHandler(new \Dapr\Client\Transport\GuzzleTransport($stack->client))->delete(
            'store',
            '0',
            new \Dapr\Client\DeleteTransactionRequest(
                '1',
                'e1',
                ['partition' => 'item'],
                Consistency::StrongFirstWrite,
            ),
        );

        self::assertCount(2, $stack->history);
        $this->assertRequestMethod('DELETE', $stack->history[0]['request']);
        $plain = $stack->history[0]['request'];
        $conditional = $stack->history[1]['request'];
        $this->assertRequestUri('/v1.0/state/store/0', $plain);
        $this->assertRequestUri('/v1.0/state/store/1', $conditional);
        self::assertFalse($plain->hasHeader('If-Match'));
        self::assertSame('e1', $conditional->getHeaderLine('If-Match'));
        parse_str($plain->getUri()->getQuery(), $plainQuery);
        parse_str($conditional->getUri()->getQuery(), $conditionalQuery);
        self::assertSame('eventual', $plainQuery['consistency']);
        self::assertSame('last-write', $plainQuery['concurrency']);
        self::assertSame('item', $conditionalQuery['metadata_partition']);
        self::assertSame('strong', $conditionalQuery['consistency']);
        self::assertSame('first-write', $conditionalQuery['concurrency']);
    }

    /** @return iterable<string, array{Closure(\Dapr\Client\Handlers\StateHandler): mixed}> */
    public static function bodyKeyCalls(): iterable
    {
        yield 'save' => [static fn($handler): mixed => $handler->save('store', new StateItem('', 1))];
        yield 'bulk get' => [static fn($handler): mixed => $handler->getBulk('store', ['a', '..'])];
        yield 'transaction' => [static fn($handler): mixed => $handler->transaction('store', [
            new \Dapr\Client\DeleteTransactionRequest('.'),
        ])];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bodyKeyCalls')]
    public function testAnInvalidKeyInARequestBodyIsRejectedBeforeAnyRequest(Closure $call): void
    {
        $stack = $this->getHttpClientStack([]);

        try {
            $call($this->getNewStateHandler($stack->client));
            self::fail('An empty, "." or ".." key must be rejected');
        } catch (\InvalidArgumentException) {
        }

        self::assertCount(0, $stack->history);
    }
}
