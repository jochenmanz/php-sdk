<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Cache;

use Dapr\Bridge\Symfony\Cache\Internal\DaprCacheItem;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use stdClass;

class DaprCachePoolTest extends TestCase
{
    private StateHandler $state;
    private DaprCachePool $pool;

    protected function setUp(): void
    {
        $this->state = $this->createMock(StateHandler::class);
        $this->pool = new DaprCachePool($this->state, 'statestore', 'cache:');
    }

    public function testGetItemMiss(): void
    {
        $this->state->expects($this->once())->method('get')->with('statestore', 'cache:my-key')->willReturn(new StateItem('cache:my-key', null));

        $item = $this->pool->getItem('my-key');

        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());
        $this->assertSame('my-key', $item->getKey());
    }

    public function testWideArrayExceedsDeterministicWorkBudget(): void
    {
        $this->state->expects($this->never())->method('save');
        self::assertFalse($this->pool->save(new DaprCacheItem('wide')->set(array_fill(0, 10_001, 1))));
    }

    public function testSharedObjectDagAndCycleArePreserved(): void
    {
        $value = new stdClass();
        $value->self = $value;
        for ($i = 0; $i < 30; ++$i) {
            $value = (object) ['left' => $value, 'right' => $value];
        }
        $this->state->expects($this->once())->method('save');
        $pool = new DaprCachePool($this->state, serializationKey: 'trusted');
        self::assertTrue($pool->save(new DaprCacheItem('dag')->set($value)));
    }

    public function testCommitRetainsRejectedEntriesAndDoesNotResendSuccessfulEntries(): void
    {
        $this->state->expects($this->exactly(2))->method('save');
        $accepted = new DaprCacheItem('accepted')->set('value');
        $rejected = new DaprCacheItem('rejected')->set('queued');
        $this->pool->saveDeferred($accepted);
        $this->pool->saveDeferred($rejected);
        $rejected->set(new stdClass());
        self::assertFalse($this->pool->commit());
        $rejected->set('repaired');
        self::assertTrue($this->pool->commit());
        self::assertTrue($this->pool->commit());
    }

    public function testNestedResourceIsRejectedBeforeSerializationHooks(): void
    {
        $this->state->expects($this->never())->method('save');
        $resource = fopen('php://memory', 'r+');
        try {
            $value = new CacheResourceSentinel($resource);
            $pool = new DaprCachePool($this->state, serializationKey: 'trusted');
            self::assertFalse($pool->save(new DaprCacheItem('resource')->set(['nested' => $value])));
            self::assertFalse($value->serialized);
        } finally {
            fclose($resource);
        }
    }

    public function testGetItemHit(): void
    {
        $payload = ['value' => 'stored-value', 'expiration' => null];

        $this->state->expects($this->once())->method('get')->willReturn(new StateItem('cache:my-key', $payload));

        $item = $this->pool->getItem('my-key');

        $this->assertTrue($item->isHit());
        $this->assertSame('stored-value', $item->get());
    }

    public function testGetItemTreatsStringExpirationAsMiss(): void
    {
        $this->state->expects($this->once())->method('get')->willReturn(new StateItem('cache:my-key', ['value' => 'stale', 'expiration' => '1']));

        $item = $this->pool->getItem('my-key');

        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());
    }

    public function testGetItemTreatsMalformedExpirationAsMiss(): void
    {
        $this->state
            ->expects($this->once())
            ->method('get')
            ->willReturn(new StateItem('cache:my-key', ['value' => 'stale', 'expiration' => 'not-a-timestamp']));

        $item = $this->pool->getItem('my-key');

        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());
    }

    public function testSaveStoresValue(): void
    {
        $this->state
            ->expects($this->once())
            ->method('save')
            ->with('statestore', $this->callback(static fn(StateItem $item): bool => $item->key === 'cache:my-key' && $item->metadata === []));

        $item = new DaprCacheItem('my-key');
        $item->set('hello');

        $this->assertTrue($this->pool->save($item));
    }

    public function testSaveWithTtl(): void
    {
        $this->state
            ->expects($this->once())
            ->method('save')
            ->with('statestore', $this->callback(static fn(StateItem $item): bool => $item->key === 'cache:my-key' && $item->metadata === ['ttlInSeconds' => '60']));

        $item = new DaprCacheItem('my-key');
        $item->set('hello');
        $item->expiresAfter(60);

        $this->pool->save($item);
    }

    public function testSaveRejectsForeignItem(): void
    {
        $foreign = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $this->assertFalse($this->pool->save($foreign));
    }

    public function testHasItemDelegatesToGetItem(): void
    {
        $this->state->method('get')->willReturn(new StateItem('missing', null));

        $this->assertFalse($this->pool->hasItem('missing'));
    }

    public function testDeleteItemDeletesFromStore(): void
    {
        $this->state->expects($this->once())->method('delete')->with('statestore', 'cache:my-key');

        $this->assertTrue($this->pool->deleteItem('my-key'));
    }

    public function testDeleteItemsDeletesMultiple(): void
    {
        $this->state->expects($this->exactly(2))->method('delete');

        $this->assertTrue($this->pool->deleteItems(['a', 'b']));
    }

    public function testSaveDeferredAndCommit(): void
    {
        $this->state
            ->expects($this->once())
            ->method('save')
            ->with('statestore', $this->callback(static fn(StateItem $item): bool => $item->key === 'cache:deferred-key' && $item->metadata === []));

        $item = new DaprCacheItem('deferred-key');
        $item->set('later');
        $this->pool->saveDeferred($item);
        $this->pool->commit();
    }

    public function testSavesCheckTheKeyAndADeferredValueThatCannotBeStoredIsRefusedAtOnce(): void
    {
        $this->state->expects($this->never())->method('save');

        self::assertFalse($this->pool->saveDeferred(new DaprCacheItem('object')->set(new stdClass())));
        self::assertTrue($this->pool->commit(), 'Unstorable deferred items must not be queued');
        try {
            $this->pool->save(new DaprCacheItem('../bad')->set('v'));
            self::fail('Invalid key must be rejected');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->pool->saveDeferred(new DaprCacheItem('../bad')->set('v'));
    }

    public function testADeferredEntryIsReadBackBeforeItIsCommitted(): void
    {
        $this->state->expects($this->never())->method('get');
        $this->pool->saveDeferred(new DaprCacheItem('k')->set('v1'));

        $item = $this->pool->getItem('k');

        self::assertTrue($item->isHit());
        self::assertSame('v1', $item->get());
    }

    public function testASaveSupersedesAnOlderDeferredEntryOfTheSameKey(): void
    {
        $sent = [];
        $this->state->expects($this->once())->method('save')->willReturnCallback(static function (string $store, StateItem $item) use (
            &$sent,
        ): void {
            $sent[] = $item->key;
        });
        $this->pool->saveDeferred(new DaprCacheItem('k')->set('v1'));
        $this->pool->save(new DaprCacheItem('k')->set('v2'));

        self::assertTrue($this->pool->commit());
        self::assertSame(['cache:k'], $sent, 'Only v2 should be sent; superseded deferred v1 must not follow it');
    }

    public function testClearReportsFailureWhenPersistedEntriesCannotBeEnumerated(): void
    {
        $item = new DaprCacheItem('k');
        $item->set('v');
        $this->pool->saveDeferred($item);

        $this->state->expects($this->never())->method('save');
        self::assertFalse($this->pool->clear());
        $this->pool->commit();
    }

    public function testRejectsInvalidKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->pool->getItem('key with spaces');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidKeys(): iterable
    {
        yield 'spaces' => ['key with spaces'];
        yield 'empty' => [''];
        yield 'reserved character' => ['a:b'];
        yield 'trailing newline' => ["key\n"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidKeys')]
    public function testAnInvalidKeyThrowsThePsr6Exception(string $key): void
    {
        $this->state->expects($this->never())->method('get');
        $this->expectException(\Psr\Cache\InvalidArgumentException::class);
        $this->pool->getItem($key);
    }

    public function testSavingAnExpiredItemRemovesItInsteadOfStoringItForever(): void
    {
        $this->state->expects($this->never())->method('save');
        $deleted = [];
        $this->state->expects($this->exactly(4))->method('delete')->willReturnCallback(
            static function (string $store, string $key) use (&$deleted): void {
                $deleted[] = $key;
            },
        );

        self::assertTrue($this->pool->save(new DaprCacheItem('a')->set('v')->expiresAfter(-5)));
        self::assertTrue($this->pool->save(new DaprCacheItem('b')->set('v')->expiresAfter(0)));
        $past = new DateInterval('PT5S');
        $past->invert = 1;
        self::assertTrue($this->pool->save(new DaprCacheItem('c')->set('v')->expiresAfter($past)));
        $this->pool->saveDeferred(new DaprCacheItem('d')->set('v')->expiresAt(new DateTimeImmutable('-1 minute')));
        self::assertTrue($this->pool->commit());

        self::assertSame(['cache:a', 'cache:b', 'cache:c', 'cache:d'], $deleted);
    }

    public function testAuthenticatedWireRoundtrip(): void
    {
        $wire = null;
        $this->state
            ->method('save')
            ->willReturnCallback(static function (string $store, StateItem $item) use (&$wire): void {
                $wire = json_encode($item->value, JSON_THROW_ON_ERROR);
            });
        $this->state
            ->method('get')
            ->willReturnCallback(static function () use (&$wire) {
                return new StateItem('key', json_decode($wire, true, flags: JSON_THROW_ON_ERROR));
            });
        $pool = new DaprCachePool($this->state, serializationKey: 'test-secret');
        foreach ([
            null,
            false,
            42,
            1.25,
            "binary\xff",
            ['nested' => [false, null]],
            new DateTimeImmutable('2025-01-01'),
        ] as $value) {
            self::assertTrue($pool->save(new DaprCacheItem('wire')->set($value)));
            self::assertTrue($pool->getItem('wire')->isHit());
            self::assertEquals($value, $pool->getItem('wire')->get());
        }
        self::assertFalse(
            new DaprCachePool($this->state)
                ->getItem('wire')
                ->isHit(),
        );
        self::assertFalse(
            new DaprCachePool($this->state, serializationKey: 'wrong')
                ->getItem('wire')
                ->isHit(),
        );
    }

    public function testUntrustedObjectDoesNotWakeUp(): void
    {
        $this->state
            ->method('get')
            ->willReturn(new StateItem('wire', [
                'codec' => 1,
                'value' => base64_encode('O:19:"CacheWakeupSentinel":0:{}'),
                'expiration' => null,
            ]));
        self::assertFalse($this->pool->getItem('wire')->isHit());
        self::assertFalse(CacheWakeupSentinel::$woke);
    }
}

class CacheWakeupSentinel
{
    public static bool $woke = false;

    public function __wakeup(): void
    {
        self::$woke = true;
    }
}

class CacheResourceSentinel
{
    public bool $serialized = false;

    public function __construct(
        private mixed $resource,
    ) {}

    public function __serialize(): array
    {
        $this->serialized = true;
        return ['resource' => $this->resource];
    }
}
