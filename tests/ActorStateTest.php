<?php

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\Cache\CacheInterface;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\Internal\KeyResponse;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\State\Transaction;
use DI\DependencyException;
use DI\NotFoundException;
use GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/DaprTests.php';

class ActorStateTest extends DaprTests
{
    public function testBackedEnumRoundTripsThroughActorState(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(204),
            new Response(KeyResponse::SUCCESS, body: '1'),
        ]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'actor');
        $newState = static function () use ($handler, $reference): EnumActorState {
            $state = new EnumActorState($handler, new \Psr\Log\NullLogger());
            $state->init($reference, new MemoryCache($reference, 'enum'));

            return $state;
        };

        $state = $newState();
        $state->status = ActorStateStatus::Ready;
        $state->saveState();

        self::assertSame(ActorStateStatus::Ready, $newState()->status);
        $this->assertRequestBody(
            '[{"operation":"upsert","request":{"key":"status","value":1}}]',
            $stack->history[0]['request'],
        );
        $this->assertRequestUri('/v1.0/actors/actor/id/state/status', $stack->history[1]['request']);
    }

    public function testActorTurnCommitsAllStatesInOneTransaction(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $firstCache = $this->recordingCache('first');
        $secondCache = $this->recordingCache('second');
        $first = $this->getStartedState('actor', 'id', $handler, $firstCache);
        $second = $this->getSecondState($handler, $secondCache);
        $first->state = 'one';
        $second->other = 'two';

        $this->resolve(\Dapr\Actors\Internal\ActorStateManager::class)->commit(['first' => $first, 'second' => $second]);

        $this->assertCount(1, $stack->history);
        $this->assertRequestUri('/v1.0/actors/actor/id/state', $stack->history[0]['request']);
        $this->assertRequestBody($this->upserts(['state' => 'one', 'other' => 'two']), $stack->history[0]['request']);
        $this->assertSame(1, $firstCache->flushes);
        $this->assertSame(1, $secondCache->flushes);
    }

    public function testBatchKeepsDeletesAndUpsertsOfAllStatesInOrder(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $first = $this->getStartedState('actor', 'id', $handler);
        $second = $this->getSecondState($handler, $this->recordingCache('second'));
        unset($first->state);
        $second->other = 'two';

        $this->resolve(\Dapr\Actors\Internal\ActorStateManager::class)->commit([$first, $second]);

        $this->assertRequestBody(
            json_encode([
                ['operation' => 'delete', 'request' => ['key' => 'state']],
                ['operation' => 'upsert', 'request' => ['key' => 'other', 'value' => 'two']],
            ]),
            $stack->history[0]['request'],
        );
    }

    public function testRejectedTransactionAcknowledgesNothingAndCanBeRetried(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(500, body: '{"errorCode":"ERR_STATE_SAVE","message":"failed"}'),
            new Response(204),
        ]);
        $handler = $this->getNewActorHandler($stack->client);
        $firstCache = $this->recordingCache('first');
        $secondCache = $this->recordingCache('second');
        $first = $this->getStartedState('actor', 'id', $handler, $firstCache);
        $second = $this->getSecondState($handler, $secondCache);
        $first->state = 'one';
        $second->other = 'two';
        $manager = $this->resolve(\Dapr\Actors\Internal\ActorStateManager::class);

        try {
            $manager->commit([$first, $second]);
            $this->fail('A rejected transaction must fail the commit');
        } catch (\Dapr\Exceptions\SaveStateFailure) {
            $this->assertCount(1, $stack->history);
        }

        $this->assertSame([0, 0], [$firstCache->flushes, $secondCache->flushes]);
        $this->assertSame([0, 0], [$firstCache->resets, $secondCache->resets]);
        $this->assertSame('one', $firstCache->getKey('state'));
        $this->assertSame('two', $secondCache->getKey('other'));

        $manager->commit([$first, $second]);

        $this->assertCount(2, $stack->history);
        $this->assertRequestBody($this->upserts(['state' => 'one', 'other' => 'two']), $stack->history[1]['request']);
        $this->assertSame([1, 1], [$firstCache->flushes, $secondCache->flushes]);
    }

    public function testUnacknowledgedStatusKeepsPendingOperations(): void
    {
        $stack = $this->getHttpClientStack([new Response(200), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $cache = $this->recordingCache('first');
        $state = $this->getStartedState('actor', 'id', $handler, $cache);
        $state->state = 'one';
        $manager = $this->resolve(\Dapr\Actors\Internal\ActorStateManager::class);

        try {
            $manager->commit([$state]);
            $this->fail('A sidecar status other than 204 must fail the commit');
        } catch (\Dapr\Exceptions\SaveStateFailure) {
            $this->assertSame(0, $cache->flushes);
        }

        $manager->commit([$state]);

        $this->assertCount(2, $stack->history);
        $this->assertRequestBody($this->upserts(['state' => 'one']), $stack->history[1]['request']);
    }

    public function testConflictingPendingKeysAreRejectedBeforeAnyRequest(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $firstCache = $this->recordingCache('first');
        $secondCache = $this->recordingCache('second');
        $first = $this->getStartedState('actor', 'id', $handler, $firstCache);
        $second = $this->getStartedState('actor', 'id', $handler, $secondCache);
        $first->state = 'same';
        $second->state = 'same';

        try {
            $this->resolve(\Dapr\Actors\Internal\ActorStateManager::class)->commit([$first, $second]);
            $this->fail('A key pending in two states must be rejected');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString("'state'", $exception->getMessage());
        }

        $this->assertCount(0, $stack->history);
        $this->assertSame([0, 0], [$firstCache->flushes, $secondCache->flushes]);

        $first->saveState();

        $this->assertCount(1, $stack->history);
        $this->assertRequestBody($this->upserts(['state' => 'same']), $stack->history[0]['request']);
    }

    public function testStatesOfDifferentActorsAreRejectedBeforeAnyRequest(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $first = $this->getStartedState('actor', 'id', $handler);
        $other = $this->getSecondState(
            $handler,
            $this->recordingCache('second'),
            new ActorReference('other-id', 'actor'),
        );
        $first->state = 'one';
        $other->other = 'two';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('same actor');
        try {
            $this->resolve(\Dapr\Actors\Internal\ActorStateManager::class)->commit([$first, $other]);
        } finally {
            $this->assertCount(0, $stack->history);
        }
    }

    public function testCacheFlushFailureAfterCommitNeverResendsOperations(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $failingCache = $this->recordingCache('first');
        $failingCache->failFlushes = 1;
        $healthyCache = $this->recordingCache('second');
        $first = $this->getStartedState('actor', 'id', $handler, $failingCache);
        $second = $this->getSecondState($handler, $healthyCache);
        $first->state = 'one';
        $second->other = 'two';
        $manager = $this->resolve(\Dapr\Actors\Internal\ActorStateManager::class);

        $manager->commit([$first, $second]);

        // The cache that missed the commit is emptied in memory and flushed empty, so it cannot serve stale values.
        $this->assertSame(1, $failingCache->resets);
        $this->assertSame(2, $failingCache->flushes);
        $this->assertFalse($failingCache->hasKey('state'));
        $this->assertSame(0, $healthyCache->resets);
        $this->assertSame('two', $healthyCache->getKey('other'));

        $manager->commit([$first, $second]);

        $this->assertCount(1, $stack->history);
    }

    public function testCacheInvalidationFailureDoesNotFailTheCommittedTurn(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $cache = $this->recordingCache('first');
        $cache->failFlushes = 2;
        $state = $this->getStartedState('actor', 'id', $handler, $cache);
        $state->state = 'one';
        $manager = $this->resolve(\Dapr\Actors\Internal\ActorStateManager::class);

        $manager->commit([$state]);
        $manager->commit([$state]);

        $this->assertCount(1, $stack->history);
    }

    public function testWriteBeforeInitIsRejectedAtInit(): void
    {
        $handler = $this->getNewActorHandler($this->getHttpClientStack([])->client);
        $state = new class($handler, $this->resolve(\Psr\Log\LoggerInterface::class)) extends ActorState {
            public string $other = '';
        };
        $state->other = 'never persisted';

        try {
            $state->init(new ActorReference('id', 'actor'), new MemoryCache(new ActorReference('actor', 'id'), 'test'));
            self::fail('init() must reject a state written before initialization');
        } catch (IllegalStateTransition $transition) {
            self::assertStringContainsString('other', $transition->getMessage());
        }
    }

    public function testInitTwiceIsRejectedInsteadOfRecordingDeletes(): void
    {
        $handler = $this->getNewActorHandler($this->getHttpClientStack([])->client);
        $state = $this->getStartedState('actor', 'id', $handler);

        $this->expectException(IllegalStateTransition::class);
        $state->init(new ActorReference('id', 'actor'), new MemoryCache(new ActorReference('actor', 'id'), 'test'));
    }

    public function testUndeclaredAccessBeforeInitIsAnIllegalTransition(): void
    {
        $handler = $this->getNewActorHandler($this->getHttpClientStack([])->client);
        $state = $this->getState($handler);

        $this->expectException(IllegalStateTransition::class);
        $state->not_declared = 'x';
    }

    public function testIssetOfAnUndeclaredPropertyIsFalseAndUnsetRefusesIt(): void
    {
        $stack = $this->getHttpClientStack([]);
        $state = $this->getStartedState('actor', 'id', $this->getNewActorHandler($stack->client));

        $this->assertFalse(isset($state->not_declared));
        $this->assertTrue(empty($state->not_declared));
        try {
            unset($state->not_declared);
            $this->fail('unsetting an undeclared property must not queue a delete');
        } catch (\InvalidArgumentException) {
        }
        $this->assertCount(0, $stack->history, 'No read request should be sent');
    }

    public function testOnlyPublicInstancePropertiesAreActorState(): void
    {
        $stack = $this->getHttpClientStack([]);
        $state = new class($this->getNewActorHandler($stack->client), new \Psr\Log\NullLogger()) extends ActorState {
            public static int $instances = 0;

            public string $name = '';

            protected string $secret = 'mine';

            public function secret(): string
            {
                return $this->secret;
            }
        };
        $state->init(new ActorReference('id', 'actor'), new MemoryCache(new ActorReference('id', 'actor'), 'test'));

        self::assertNull($state->secret, 'Non-public property should read as null like an undeclared property');
        self::assertFalse(isset($state->secret));
        foreach ([
            static function () use ($state): void {
                $state->secret = 'leaked';
            },
            static function () use ($state): void {
                unset($state->secret);
            },
        ] as $write) {
            try {
                $write();
                self::fail('Non-public property must be rejected');
            } catch (\InvalidArgumentException) {
            }
        }
        $state->saveState();

        self::assertSame('mine', $state->secret());
        self::assertCount(0, $stack->history, 'No state request should be sent');
    }

    public function testSaveStateBeforeInitIsAnIllegalTransition(): void
    {
        $handler = $this->getNewActorHandler($this->getHttpClientStack([])->client);

        $this->expectException(IllegalStateTransition::class);
        $this->getState($handler)->saveState();
    }

    public function testSaveEmptyTransaction(): void
    {
        $stack = $this->getHttpClientStack([]);
        $handler = $this->getNewActorHandler($stack->client);
        $state = $this->getStartedState('type', uniqid(), $handler);
        $state->saveState();
        $this->assertCount(0, $stack->history);
    }

    private function getStartedState(
        string $type,
        string $id,
        ActorHandler $handler,
        ?CacheInterface $cache = null,
    ): ActorState {
        $state = $this->getState($handler);
        $state->init(new ActorReference($id, $type), $cache ?? new MemoryCache(new ActorReference($type, $id), 'test'));

        return $state;
    }

    private function getSecondState(
        ActorHandler $handler,
        CacheInterface $cache,
        ActorReference $reference = new ActorReference('id', 'actor'),
    ): ActorState {
        $state = new class($handler, $this->resolve(\Psr\Log\LoggerInterface::class)) extends ActorState {
            public string $other = '';
        };
        $state->init($reference, $cache);

        return $state;
    }

    private function recordingCache(string $stateName): RecordingActorCache
    {
        return new RecordingActorCache(new ActorReference('id', 'actor'), $stateName);
    }

    /** @param array<string, string> $values */
    private function upserts(array $values): string
    {
        $operations = [];
        foreach ($values as $key => $value) {
            $operations[] = ['operation' => 'upsert', 'request' => ['key' => $key, 'value' => $value]];
        }

        return json_encode($operations);
    }

    private function getState(ActorHandler $handler): ActorState
    {
        return new class($handler, $this->resolve(\Psr\Log\LoggerInterface::class)) extends ActorState {
            public function __construct(ActorHandler $actorHandler, \Psr\Log\LoggerInterface $logger)
            {
                parent::__construct($actorHandler, $logger);
            }

            public string $state = 'initial';
        };
    }

    public function testSave(): void
    {
        $stack = $this->getHttpClientStack([new Response(204), new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $state = $this->getStartedState('actor', 'id', $handler);
        $state->state = 'ok';

        $state->saveState();
        $request = $this->getLastRequest($stack);
        $this->assertRequestUri('/v1.0/actors/actor/id/state', $request);
        $this->assertRequestBody(
            json_encode([
                [
                    'operation' => 'upsert',
                    'request' => [
                        'key' => 'state',
                        'value' => 'ok',
                    ],
                ],
            ]),
            $request,
        );

        unset($state->state);

        $state->saveState();
        $request = $this->getLastRequest($stack);
        $this->assertRequestUri('/v1.0/actors/actor/id/state', $request);
        $this->assertRequestBody(
            json_encode([
                [
                    'operation' => 'delete',
                    'request' => [
                        'key' => 'state',
                    ],
                ],
            ]),
            $request,
        );
    }

    public function testSaveInvalidProp(): void
    {
        $handler = $this->createStub(ActorHandler::class);
        $state = $this->getStartedState('type', uniqid(), $handler);
        $this->expectException(InvalidArgumentException::class);
        $state->no_prop = true;
    }

    public function testLoadingValue(): void
    {
        $stack = $this->getHttpClientStack([new Response(KeyResponse::SUCCESS, body: '"hello world"')]);
        $handler = $this->getNewActorHandler($stack->client);
        $id = uniqid();
        $state = $this->getStartedState('type', $id, $handler);

        $this->assertSame('hello world', $state->state);
        $this->assertSame('hello world', $state->state);

        $request = $this->getLastRequest($stack);
        $this->assertRequestUri("/v1.0/actors/type/$id/state/state", $request);
        $this->assertRequestMethod('GET', $request);
    }

    public function testLoadingNoValue(): void
    {
        $stack = $this->getHttpClientStack([new Response(KeyResponse::KEY_NOT_FOUND)]);
        $handler = $this->getNewActorHandler($stack->client);
        $id = uniqid();
        $state = $this->getStartedState('type', $id, $handler);

        $this->assertSame('initial', $state->state);
        $this->assertSame('initial', $state->state);
        $request = $this->getLastRequest($stack);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri("/v1.0/actors/type/$id/state/state", $request);
    }

    public function testSaveActorStateStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $transaction = new Transaction();
        $transaction->upsert('key', 'value');
        $handler->saveActorState($reference, $transaction);
        $this->assertCount(1, $stack->history);
    }

    public function testSaveActorStateSendsAnEmptyObjectAsAnObject(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $transaction = new Transaction();
        $transaction->upsert('object', new \stdClass());
        $transaction->upsert('list', []);

        $this->getNewActorHandler($stack->client)->saveActorState(new ActorReference('id', 'type'), $transaction);

        $this->assertSame(
            '[{"operation":"upsert","request":{"key":"object","value":{}}},'
            . '{"operation":"upsert","request":{"key":"list","value":[]}}]',
            (string) $this->getLastRequest($stack)->getBody(),
        );
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function reminderData(): iterable
    {
        yield 'a string' => ['"hello"', 'hello'];
        yield 'a numeric string' => ['"123"', '123'];
        yield 'a number' => ['123', 123];
        yield 'an object' => ['{"a":1}', ['a' => 1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reminderData')]
    public function testGetActorReminderKeepsItsDataAsSent(string $json, mixed $expected): void
    {
        $stack = $this->getHttpClientStack([
            new Response(200, body: '{"dueTime":"0h0m1s0us","period":"R3/PT5S","data":' . $json . '}'),
        ]);

        $reminder = $this->getNewActorHandler($stack->client)->getActorReminder(new ActorReference('id', 'type'), 'r');

        $this->assertSame($expected, $reminder?->data);
        $this->assertSame(3, $reminder?->repetitions);
        $this->assertSame(5, $reminder?->period?->s);
    }

    public function testARepeatingReminderSendsItsPeriodAsAnIsoRepeatingInterval(): void
    {
        $reminder = new \Dapr\Actors\Reminder('r', new \DateInterval('PT1S'), null, new \DateInterval('PT5S'), 3);

        $this->assertSame('R3/P0Y0M0DT0H0M5S', $reminder->jsonSerialize()['period']);
    }

    public function testACancelledCacheFlushLeavesNoStateHoldingCommittedOperations(): void
    {
        $handler = $this->getNewActorHandler($this->getHttpClientStack([new Response(204)])->client);
        $reference = new ActorReference('id', 'type');
        $first = new class($handler, new \Psr\Log\NullLogger()) extends ActorState {
            public ?string $a = null;
        };
        $first->init($reference, new class($reference, 'first') extends MemoryCache {
            #[\Override]
            public function flushCache(): void
            {
                throw new \Dapr\Exceptions\TaskCancelled();
            }
        });
        $second = new class($handler, new \Psr\Log\NullLogger()) extends ActorState {
            public ?string $b = null;
        };
        $second->init($reference, new MemoryCache($reference, 'second'));
        $first->a = 'a';
        $second->b = 'b';

        try {
            ActorState::saveBatch([$first, $second]);
            $this->fail('Cancellation must propagate');
        } catch (\Dapr\Exceptions\TaskCancelled) {
        }

        $pending = static fn(ActorState $state): array => new \ReflectionProperty(ActorState::class, 'transaction')
            ->getValue($state)
            ->getTransaction();
        $this->assertSame([], $pending($second), 'Committed operations must not be resent');
    }

    public function testSaveActorStateNon204ThrowsInsteadOfReturningAFlag(): void
    {
        $stack = $this->getHttpClientStack([new Response(200)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $transaction = new Transaction();
        $transaction->upsert('key', 'value');
        $this->expectException(\Dapr\Exceptions\DaprException::class);
        $handler->saveActorState($reference, $transaction);
    }

    public function testGetActorStateWithAnUnexpectedSuccessStatusThrowsADaprExceptionWithTheStatus(): void
    {
        $stack = $this->getHttpClientStack([new Response(202)]);
        $handler = $this->getNewActorHandler($stack->client);

        try {
            $handler->getActorState(new ActorReference('id', 'type'), 'key');
            $this->fail('An unexpected status must not pass as a value.');
        } catch (\Dapr\Exceptions\DaprException $failure) {
            $this->assertSame(202, $failure->getStatusCode());
        }
    }

    public function testInvokingAGetOrDeleteWithAParameterIsRefusedInsteadOfDroppingIt(): void
    {
        $stack = $this->getHttpClientStack([new Response(200, body: '1'), new Response(200, body: '1')]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');

        foreach (['GET', 'DELETE'] as $verb) {
            try {
                $handler->invokeActorMethod($verb, $reference, 'method', ['lost' => true]);
                $this->fail("{$verb} must reject a parameter");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertCount(0, $stack->history, 'No request should be sent');
        $handler->invokeActorMethod('GET', $reference, 'method');
        $this->assertCount(1, $stack->history, 'GET without a parameter should still succeed');
    }

    public function testCreateActorReminderStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $reminder = new \Dapr\Actors\Reminder('test', new \DateInterval('PT1S'), []);
        $handler->createActorReminder($reference, $reminder);
        $this->addToAssertionCount(1);
    }

    public function testCreateActorTimerStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $timer = new \Dapr\Actors\Timer('test', new \DateInterval('PT1S'), new \DateInterval('PT1S'), 'method');
        $handler->createActorTimer($reference, $timer);
        $this->addToAssertionCount(1);
    }

    public function testDeleteActorReminderStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $handler->deleteActorReminder($reference, 'test');
        $this->addToAssertionCount(1);
    }

    public function testDeleteActorTimerStatus204(): void
    {
        $stack = $this->getHttpClientStack([new Response(204)]);
        $handler = $this->getNewActorHandler($stack->client);
        $reference = new ActorReference('id', 'type');
        $handler->deleteActorTimer($reference, 'test');
        $this->addToAssertionCount(1);
    }

    public function testLoadingNoActor(): void
    {
        $stack = $this->getHttpClientStack([new Response(KeyResponse::ACTOR_NOT_FOUND)]);
        $handler = $this->getNewActorHandler($stack->client);
        $id = uniqid();
        $state = $this->getStartedState('nope', $id, $handler);

        $this->expectException(DaprException::class);

        $state->state;
    }

    public function testIsSet(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(KeyResponse::SUCCESS, body: '"test"'),
            new Response(KeyResponse::SUCCESS, body: 'null'),
        ]);
        $handler = $this->getNewActorHandler($stack->client);
        $id = uniqid();
        $state = $this->getStartedState('type', $id, $handler);

        $this->assertTrue(isset($state->state));
        $this->assertTrue(isset($state->state));
        $request = $this->getLastRequest($stack);
        $this->assertRequestUri("/v1.0/actors/type/$id/state/state", $request);
        $this->assertRequestMethod('GET', $request);

        $state->rollBack();

        $this->assertFalse(isset($state->state));
        $request = $this->getLastRequest($stack);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri("/v1.0/actors/type/$id/state/state", $request);
    }
}

enum ActorStateStatus: int
{
    case Ready = 1;
}

class EnumActorState extends ActorState
{
    public ?ActorStateStatus $status = null;
}

class RecordingActorCache extends MemoryCache
{
    public int $flushes = 0;
    public int $resets = 0;
    public int $failFlushes = 0;

    #[\Override]
    public function flushCache(): void
    {
        $this->flushes++;
        if ($this->failFlushes > 0) {
            $this->failFlushes--;
            throw new RuntimeException('cache failure');
        }
    }

    #[\Override]
    public function reset(): void
    {
        $this->resets++;
        parent::reset();
    }
}
