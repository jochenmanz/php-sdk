<?php

declare(strict_types=1);

namespace Dapr\Tests\State;

use Dapr\Consistency\Consistency;
use Dapr\Exceptions\DeleteStateFailure;
use Dapr\Exceptions\SaveStateFailure;
use Dapr\Exceptions\StaleObjectEtags;
use Dapr\State\Attributes\StateStore;
use Dapr\State\StateItem;
use Dapr\State\StateManager;
use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\TestState;
use GuzzleHttp\Psr7\Response;
use LogicException;

final class StateManagerTest extends DaprTests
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

    public function testSaveSendsTheStateItem()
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

    public function testSaveStateWithStaleEtagThrows(): void
    {
        $stack = $this->getHttpClientStack([new Response(409)]);
        $stateManager = new StateManager($this->getNewStateHandler($stack->client));

        $this->expectException(SaveStateFailure::class);
        $this->expectExceptionMessage("State 'key' in store 'store' changed since it was read");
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

    public function testSaveObjectSendsTheRequestMetadataWithEveryKey(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $stateManager = new StateManager($this->getNewStateHandler($stack->client));

        $stateManager->saveObject($this->resolve(TestState::class), metadata: ['ttlInSeconds' => '60']);

        $saved = json_decode((string) $stack->history[0]['request']->getBody(), true);
        $this->assertNotSame([], $saved);
        foreach ($saved as $item) {
            $this->assertSame(['ttlInSeconds' => '60'], $item['metadata'] ?? null, $item['key']);
        }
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
}
