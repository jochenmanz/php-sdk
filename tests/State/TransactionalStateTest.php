<?php

declare(strict_types=1);

namespace Dapr\Tests\State;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\StateAlreadyCommitted;
use Dapr\Exceptions\TransactionNotBegun;
use Dapr\Tests\DaprTests;
use Dapr\Tests\Fixtures\TestObj;
use Dapr\Tests\Fixtures\TestState;
use Dapr\Tests\Fixtures\TypedTestState;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;

#[\Dapr\State\Attributes\StateStore('store')]
final class NoDefaultTestState extends \Dapr\State\TransactionalState
{
    public int $n;
    public bool $flag = false;
}

#[\Dapr\State\Attributes\StateStore('store')]
final class PrefixTestState extends \Dapr\State\TransactionalState
{
    public string $prefix = '';
    public static string $shared = 'class default';
}

#[\Dapr\State\Attributes\StateStore('store')]
final class ScalarTestState extends \Dapr\State\TransactionalState
{
    public int $count = 0;
    public ?float $ratio = null;
    public bool $open = false;
}

#[\Dapr\State\Attributes\StateStore('store', \Dapr\Consistency\Consistency::StrongFirstWrite)]
final class StrongTestState extends \Dapr\State\TransactionalState
{
    public string $name = '';
}

#[\Dapr\State\Attributes\StateStore('store')]
final class SeveralKeysTestState extends \Dapr\State\TransactionalState
{
    public static string $shared = 'no key';
    public string $required;
    public int $second = 2;
    public int $third = 3;
}

class TransactionalStateTest extends DaprTests
{
    public function testNumbersThatVersion1StoredAsTextAreConverted(): void
    {
        $stack = $this->getHttpClientStack([new Response(
            200,
            body: '[{"key":"count","data":"42"},{"key":"ratio","data":"1.5"},{"key":"open","data":"1"}]',
        )]);
        $state = new ScalarTestState(new \Dapr\State\StateManager($this->getNewStateHandler($stack->client)), new \Psr\Log\NullLogger());

        $state->begin();

        self::assertCount(1, $stack->history);
        self::assertSame([42, 1.5, true], [$state->count, $state->ratio, $state->open]);
    }

    public function testANewKeySendsTheConsistencyLevelOfTheClassWithLastWrite(): void
    {
        $stack = $this->setupInitialLoad([new Response(200, body: '[{"key":"name"}]'), new Response(204)]);
        $state = $this->resolve(StrongTestState::class);
        $state->begin();
        $state->name = 'new';

        $state->commit();

        $operation = json_decode((string) $stack->history[1]['request']->getBody(), true)['operations'][0];
        self::assertSame(['consistency' => 'strong', 'concurrency' => 'last-write'], $operation['request']['options']);
    }

    public function testBeginIgnoresPersistedStaticProperties(): void
    {
        $stack = $this->setupInitialLoad([
            new Response(200, body: json_encode([
                ['key' => 'saved_shared', 'data' => 'persisted static value'],
                ['key' => 'saved_prefix', 'data' => 'persisted instance value'],
            ])),
        ]);
        $state = $this->resolve(PrefixTestState::class);

        $state->begin(prefix: 'saved_');

        self::assertSame('persisted instance value', $state->prefix);
        self::assertSame('class default', PrefixTestState::$shared);
        $this->assertRequestBody(
            json_encode(['keys' => ['saved_prefix'], 'parallelism' => 10]),
            $stack->history[0]['request'],
        );
    }

    public function testBegin()
    {
        $stack = $this->setupInitialLoad();
        $state = $this->make(TestState::class);
        $state->begin();
        $this->assertSame('initial', $state->with_initial);
        $this->assertInitialLoad($stack);
    }

    private function setupInitialLoad(array $initial = []): \Dapr\Tests\Mocks\MockedHttpClientContainer
    {
        $stack = $this->getHttpClientStack(
            empty($initial) ?
                [
                    new Response(
                        200, body: json_encode(
                               [
                                   ['key' => 'with_initial'],
                                   ['key' => 'without_initial'],
                                   ['key' => 'complex'],
                               ]
                           )
                    )
                ] :
                $initial
        );
        $stateHandler = $this->getNewStateHandler($stack->client);
        $this->setOverride(StateHandler::class, $stateHandler);
        return $stack;
    }

    private function assertInitialLoad(\Dapr\Tests\Mocks\MockedHttpClientContainer $stack): void
    {
        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/state/store/bulk', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    'keys' => [
                        'with_initial',
                        'without_initial',
                        'complex',
                    ],
                    'parallelism' => 10,
                ]
            ),
            $request
        );
    }

    public function testEmptyCommit()
    {
        $stack = $this->setupInitialLoad();
        $state = $this->resolve(TestState::class);
        $state->begin();
        $state->commit();
        $this->assertInitialLoad($stack);
    }

    public function testInvalidKey()
    {
        $stack = $this->setupInitialLoad([]);
        $state = $this->resolve(TestState::class);
        $state->begin();
        $this->assertInitialLoad($stack);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a property of Dapr\Tests\Fixtures\TestState, so it would not be stored.');

        $state->not_exist = true;
    }

    public function testUnsettingAnUndeclaredKeyDoesNotSendATransaction(): void
    {
        $stack = $this->setupInitialLoad();
        $state = $this->resolve(TestState::class);
        $state->begin();

        try {
            $state->__unset('not_exist');
            self::fail('Expected an undeclared key to be rejected');
        } catch (InvalidArgumentException) {
            $state->commit();
        }

        self::assertCount(1, $stack->history);
        $this->assertInitialLoad($stack);
    }

    public function testIsSet()
    {
        $stack = $this->setupInitialLoad([]);
        $state = $this->resolve(TestState::class);
        $state->begin();

        $this->assertInitialLoad($stack);

        $this->assertFalse(isset($state->complex));
        $this->assertTrue(isset($state->with_initial));

        $state->complex = new TestObj();
        $this->assertTrue(isset($state->complex));
    }

    public function testCommit()
    {
        $stack = $this->setupInitialLoad(
            [
                new Response(
                    200, body: json_encode(
                           [
                               ['key' => 'with_initial'],
                               ['key' => 'without_initial', 'data' => '1', 'etag' => '1'],
                               ['key' => 'complex'],
                           ]
                       )
                ),
                new Response(201)
            ]
        );

        $state = $this->resolve(TestState::class);
        $state->begin();

        $request = $stack->history[0]['request'];
        $this->assertRequestUri('/v1.0/state/store/bulk', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    'keys' => [
                        'with_initial',
                        'without_initial',
                        'complex',
                    ],
                    'parallelism' => 10,
                ]
            ),
            $request
        );

        $state->setSomething();
        unset($state->with_initial);
        $state->complex = new TestObj();
        $state->complex->foo = "bar";
        $state->complex = new TestObj();
        $state->complex->foo = "baz";

        $state->commit(['test' => true]);
        $request = $stack->history[1]['request'];
        $this->assertRequestUri('/v1.0/state/store/transaction', $request);
        $this->assertRequestBody(
            json_encode(
                [
                    'operations' => [
                        [
                            'operation' => 'upsert',
                            'request' => [
                                'key' => 'without_initial',
                                'value' => 'something',
                                'etag' => '1',
                                'options' => [
                                    'consistency' => 'eventual',
                                    'concurrency' => 'first-write',
                                ],
                            ],
                        ],
                        [
                            'operation' => 'delete',
                            'request' => [
                                'key' => 'with_initial',
                                'options' => [
                                    'consistency' => 'eventual',
                                    'concurrency' => 'last-write',
                                ],
                            ],
                        ],
                        [
                            'operation' => 'upsert',
                            'request' => [
                                'key' => 'complex',
                                'value' => [
                                    'foo' => 'baz',
                                ],
                                'options' => [
                                    'consistency' => 'eventual',
                                    'concurrency' => 'last-write',
                                ],
                            ],
                        ],
                    ],
                    'metadata' => [
                        'test' => 'true',
                    ],
                ]
            ),
            $request
        );

        $this->expectException(StateAlreadyCommitted::class);
        $state->commit();
    }

    public function testStateIsFrozenWhileTheCommitIsInFlight(): void
    {
        $state = null;
        $attempts = [];
        $inFlight = function () use (&$state, &$attempts): Response {
            foreach (['write' => fn() => $state->without_initial = 'late', 'unset' => function () use ($state): void {
                unset($state->with_initial);
            }, 'commit' => fn() => $state->commit(), 'begin' => fn() => $state->begin()] as $name => $attempt) {
                try {
                    $attempt();
                } catch (\Dapr\Exceptions\IllegalStateTransition $refused) {
                    $attempts[$name] = $refused->getMessage();
                }
            }

            return new Response(201);
        };
        $stack = $this->setupInitialLoad([
            new Response(200, body: json_encode([['key' => 'with_initial'], ['key' => 'without_initial']])),
            $inFlight,
        ]);
        $state = $this->resolve(TestState::class);
        $state->begin();
        $state->without_initial = 'first';

        $state->commit();

        self::assertSame(['write', 'unset', 'commit', 'begin'], array_keys($attempts));
        self::assertCount(2, $stack->history);
        self::assertSame('first', json_decode((string) $stack->history[1]['request']->getBody(), true)['operations'][0]['request']['value']);
        $this->expectException(StateAlreadyCommitted::class);
        $state->without_initial = 'after';
    }

    public function testFailedCommitReopensTheTransactionForARetry(): void
    {
        $stack = $this->setupInitialLoad([
            new Response(200, body: json_encode([['key' => 'with_initial'], ['key' => 'without_initial']])),
            new Response(500),
            new Response(201),
        ]);
        $state = $this->resolve(TestState::class);
        $state->begin();
        $state->without_initial = 'first';

        try {
            $state->commit();
            self::fail('The sidecar rejected the transaction');
        } catch (DaprException) {
        }
        $state->without_initial = 'second';
        $state->commit();

        self::assertCount(3, $stack->history);
        self::assertSame(
            'second',
            json_decode((string) $stack->history[2]['request']->getBody(), true)['operations'][0]['request']['value'],
        );
        $this->expectException(StateAlreadyCommitted::class);
        $state->without_initial = 'after';
    }

    public function testBeginTwiceDiscardsPendingOperationsAndDeletesNothing(): void
    {
        $stack = $this->setupInitialLoad([
            $this->bulkLoad(['with_initial' => 'stored']),
            $this->bulkLoad(['with_initial' => 'stored']),
        ]);
        $state = $this->resolve(TestState::class);

        $state->begin();
        $state->without_initial = 'discarded';
        $state->begin();
        $state->commit();

        self::assertCount(2, $stack->history, 'two loads and no transaction: nothing is pending, nothing is deleted');
        self::assertSame('stored', $state->with_initial);
        self::assertNull($state->without_initial);
    }

    public function testFailedReloadPreservesTheOpenTransaction(): void
    {
        $stack = $this->setupInitialLoad([
            $this->bulkLoad(['original_with_initial' => 'stored']),
            new Response(200, body: '[{"key":"other_with_initial","data":"fresh"},{"key":"other_without_initial","error":"unavailable"}]'),
            new Response(204),
        ]);
        $state = $this->resolve(TestState::class);
        $state->begin(prefix: 'original_');
        $state->with_initial = 'pending';

        try {
            $state->begin(prefix: 'other_');
            self::fail('The reload should reject the failed item.');
        } catch (\Dapr\Exceptions\DaprException $error) {
            self::assertStringContainsString('unavailable', $error->getMessage());
        }

        self::assertSame('pending', $state->with_initial);
        $state->commit();
        $request = json_decode((string) $stack->history[2]['request']->getBody(), true)['operations'][0]['request'];
        self::assertSame('original_with_initial', $request['key']);
        self::assertSame('pending', $request['value']);
    }

    public function testADirectLoadIntoABegunTransactionIsRefused(): void
    {
        $stack = $this->setupInitialLoad([$this->bulkLoad(['with_initial' => 'one'])]);
        $state = $this->resolve(TestState::class);
        $state->begin(prefix: 'a_');

        try {
            new \Dapr\State\StateManager($this->getNewStateHandler($stack->client))->loadObject($state, 'b_');
            self::fail('A load under another prefix would be staged as writes to a_');
        } catch (\Dapr\Exceptions\IllegalStateTransition) {
        }
        self::assertCount(1, $stack->history, 'only the load of begin()');
    }

    public function testADirectSaveOfABegunTransactionIsRefused(): void
    {
        $stack = $this->setupInitialLoad([$this->bulkLoad(['with_initial' => 'one'])]);
        $state = $this->resolve(TestState::class);
        $state->begin(prefix: 'a_');

        try {
            new \Dapr\State\StateManager($this->getNewStateHandler($stack->client))->saveObject($state);
            self::fail('A direct save would bypass the open transaction');
        } catch (\Dapr\Exceptions\IllegalStateTransition) {
        }
        self::assertCount(1, $stack->history, 'only the load of begin()');
    }

    public function testBeginAfterCommitReloadsAndCommitsOnlyNewWrites(): void
    {
        $stack = $this->setupInitialLoad([
            $this->bulkLoad(['with_initial' => 'one']),
            new Response(204),
            $this->bulkLoad(['with_initial' => 'one']),
            new Response(204),
        ]);
        $state = $this->resolve(TestState::class);

        $state->begin();
        $state->with_initial = 'two';
        $state->commit();
        $state->begin();
        $state->without_initial = 'three';
        $state->commit();

        self::assertCount(4, $stack->history);
        $operations = json_decode((string) $stack->history[3]['request']->getBody(), true)['operations'];
        self::assertSame(
            [['operation' => 'upsert', 'key' => 'without_initial', 'value' => 'three']],
            array_map(
                static fn(array $op): array => [
                    'operation' => $op['operation'],
                    'key' => $op['request']['key'],
                    'value' => $op['request']['value'],
                ],
                $operations,
            ),
        );
    }

    public function testReloadedValuesAndDefaultsReadBackAfterRebegin(): void
    {
        $this->setupInitialLoad([
            $this->bulkLoad(['with_initial' => 'first', 'without_initial' => 'was there']),
            $this->bulkLoad(['with_initial' => 'second']),
        ]);
        $state = $this->resolve(TestState::class);

        $state->begin();
        self::assertSame('was there', $state->without_initial);
        $state->begin();

        self::assertSame('second', $state->with_initial);
        self::assertNull($state->without_initial, 'Key absent from the store should read its declared default again');
    }

    public function testWriteBeforeBeginIsRejectedAtBegin(): void
    {
        $stack = $this->setupInitialLoad([]);
        $state = $this->resolve(TestState::class);
        $state->without_initial = 'never persisted';

        try {
            $state->begin();
            self::fail('begin() must reject state written before it was called');
        } catch (TransactionNotBegun $exception) {
            self::assertStringContainsString('without_initial', $exception->getMessage());
        }
        self::assertCount(0, $stack->history, 'Nothing should be loaded for a rejected begin()');
    }

    public function testUnsetKeyReadsAsMissingAndANullDefaultIsNotSet(): void
    {
        $this->setupInitialLoad([$this->bulkLoad(['with_initial' => 'stored'])]);
        $state = $this->resolve(TestState::class);
        $state->begin();

        self::assertTrue(isset($state->with_initial));
        self::assertFalse(isset($state->without_initial), 'A declared null default is not set');

        $state->without_initial = 'written';
        self::assertTrue(isset($state->without_initial));

        unset($state->with_initial, $state->without_initial);

        self::assertFalse(isset($state->with_initial));
        self::assertFalse(isset($state->without_initial));
        self::assertNull($state->without_initial);
    }

    public function testAPropertyWhoseDeleteIsStagedReadsAsItsDefault(): void
    {
        $this->setupInitialLoad([$this->bulkLoad(['count' => 5, 'optional' => 'stored'])]);
        $state = $this->make(TypedTestState::class);
        $state->begin();

        unset($state->count, $state->optional);

        self::assertSame([0, 'old'], [$state->count, $state->optional], 'As after the next begin()');
    }

    public function testBeginCanBeRetriedAfterAFirstLoadThatFailedHalfwayThrough(): void
    {
        $this->setupInitialLoad([
            new Response(200, body: json_encode([
                ['key' => 'count', 'data' => 5, 'etag' => '1'],
                ['key' => 'flag', 'data' => ['not' => 'a bool'], 'etag' => '1'],
            ])),
            new Response(200, body: json_encode([
                ['key' => 'count', 'data' => 7, 'etag' => '2'],
                ['key' => 'flag', 'data' => true, 'etag' => '2'],
            ])),
        ]);
        $state = $this->make(TypedTestState::class);

        $failure = null;
        try {
            $state->begin();
        } catch (\Throwable $caught) {
            $failure = $caught;
        }
        self::assertNotNull($failure, 'The store holds a value the property cannot take');
        self::assertNotInstanceOf(TransactionNotBegun::class, $failure);
        $state->begin();

        self::assertSame(7, $state->count);
        self::assertTrue($state->flag);
    }

    public function testWriteToAPropertyWithoutDefaultThatTheStoreDoesNotHoldIsRecorded(): void
    {
        $stack = $this->setupInitialLoad([
            new Response(200, body: json_encode([['key' => 'n'], ['key' => 'flag']])),
            new Response(204),
        ]);
        $state = $this->make(NoDefaultTestState::class);

        $state->begin();
        $state->n = 5;
        $state->commit();

        self::assertCount(2, $stack->history, 'Write should reach the sidecar instead of being discarded');
        $operations = json_decode((string) $stack->history[1]['request']->getBody(), true)['operations'];
        self::assertSame('n', $operations[0]['request']['key']);
        self::assertSame(5, $operations[0]['request']['value']);
    }

    public function testPublicPrefixPropertyIsCommittedWithTheStoragePrefix(): void
    {
        $stack = $this->setupInitialLoad([
            new Response(200, body: '[{"key":"storage_prefix","data":"stored"}]'),
            new Response(204),
        ]);
        $state = $this->make(PrefixTestState::class);

        $state->begin(prefix: 'storage_');
        $state->prefix = 'updated';
        $state->commit();

        self::assertCount(2, $stack->history);
        $operations = json_decode((string) $stack->history[1]['request']->getBody(), true)['operations'];
        self::assertSame('upsert', $operations[0]['operation']);
        self::assertSame('storage_prefix', $operations[0]['request']['key']);
        self::assertSame('updated', $operations[0]['request']['value']);
    }

    public function testBeginCanBeRetriedWhenTheFailedLoadHadAssignedAPropertyWithoutDefault(): void
    {
        $this->setupInitialLoad([
            new Response(200, body: json_encode([
                ['key' => 'n', 'data' => 5, 'etag' => '1'],
                ['key' => 'flag', 'data' => ['not' => 'a bool'], 'etag' => '1'],
            ])),
            new Response(200, body: json_encode([
                ['key' => 'n', 'data' => 9, 'etag' => '2'],
                ['key' => 'flag', 'data' => true, 'etag' => '2'],
            ])),
        ]);
        $state = $this->make(NoDefaultTestState::class);

        $failure = null;
        try {
            $state->begin();
        } catch (\Throwable $caught) {
            $failure = $caught;
        }
        self::assertNotNull($failure, 'The store holds a value the property cannot take');
        self::assertNotInstanceOf(TransactionNotBegun::class, $failure);
        $state->begin();

        self::assertSame(9, $state->n);
    }

    /** @param array<string, string> $stored */
    private function bulkLoad(array $stored): Response
    {
        $items = [];
        foreach (['with_initial', 'without_initial', 'complex'] as $key) {
            $items[] = array_key_exists($key, $stored)
                ? ['key' => $key, 'data' => $stored[$key], 'etag' => '1']
                : ['key' => $key];
        }

        return new Response(200, body: json_encode($items));
    }

    public function testEveryPropertyWrittenBeforeBeginIsNamed(): void
    {
        $this->setupInitialLoad([]);
        $state = $this->resolve(SeveralKeysTestState::class);
        $state->second = 20;
        $state->third = 30;

        $this->expectException(TransactionNotBegun::class);
        $this->expectExceptionMessage('second, third');
        $state->begin();
    }

    public function testEveryKeyThatTheStoreDoesNotHoldKeepsItsDefault(): void
    {
        $this->setupInitialLoad([new Response(200, body: '[]')]);
        $state = $this->resolve(SeveralKeysTestState::class);

        $state->begin();

        self::assertSame([2, 3], [$state->second, $state->third]);
    }

    public function testBeginSendsTheRequestMetadata(): void
    {
        $stack = $this->setupInitialLoad([new Response(200, body: '[]')]);

        $this->resolve(TestState::class)->begin(metadata: ['partitionKey' => 'p1']);

        $this->assertRequestQueryString('metadata.partitionKey=p1', $stack->history[0]['request']);
    }

    public function testNothingCanBeCommittedBeforeBegin(): void
    {
        $stack = $this->setupInitialLoad([]);
        $state = $this->resolve(TestState::class);

        try {
            $state->commit();
            self::fail('commit() needs a transaction');
        } catch (TransactionNotBegun $refused) {
            self::assertStringContainsString('Cannot commit', $refused->getMessage());
        }
        self::assertCount(0, $stack->history);
    }
}
