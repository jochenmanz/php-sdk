<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Cache;

use Dapr\Bridge\Symfony\Cache\Internal\DaprCacheItem;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\RecordedRequest;
use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use stdClass;

class DaprCachePoolTest extends TestCase
{
    private FakeSidecar $sidecar;
    private StateHandler $state;
    private DaprCachePool $pool;

    protected function setUp(): void
    {
        $this->sidecar = new FakeSidecar();
        $this->state = $this->sidecar->client()->state;
        $this->pool = new DaprCachePool($this->state, 'statestore', 'cache:');
    }

    private function store(string $key, mixed $entry): void
    {
        $this->state->save('statestore', new StateItem($key, $entry));
    }

    /** @return list<array<string, mixed>> the items that the sidecar was asked to save */
    private function saved(): array
    {
        return array_merge(...array_map(
            static fn(RecordedRequest $request): array => $request->method === 'POST' ? $request->json() : [],
            $this->sidecar->requests,
        ));
    }

    /** @return list<string> */
    private function deletedPaths(): array
    {
        return array_column(
            array_filter(
                $this->sidecar->requests,
                static fn(RecordedRequest $request): bool => $request->method === 'DELETE',
            ),
            'path',
        );
    }

    public function testGetItemMiss(): void
    {
        $item = $this->pool->getItem('my-key');

        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());
        $this->assertSame('my-key', $item->getKey());
        $this->assertSame(
            ['/v1.0/state/statestore/cache%3Amy-key'],
            array_column($this->sidecar->requests, 'path'),
        );
    }

    public function testWideArrayExceedsDeterministicWorkBudget(): void
    {
        self::assertFalse($this->pool->save(new DaprCacheItem('wide')->set(array_fill(0, 10_001, 1))));
        self::assertSame([], $this->sidecar->requests);
    }

    public function testSharedObjectDagAndCycleArePreserved(): void
    {
        $value = new stdClass();
        $value->self = $value;
        for ($i = 0; $i < 30; ++$i) {
            $value = (object) ['left' => $value, 'right' => $value];
        }
        $pool = new DaprCachePool($this->state, serializationKey: 'trusted');
        self::assertTrue($pool->save(new DaprCacheItem('dag')->set($value)));
        self::assertEquals($value, $pool->getItem('dag')->get());
    }

    public function testCommitRetainsRejectedEntriesAndDoesNotResendSuccessfulEntries(): void
    {
        $accepted = new DaprCacheItem('accepted')->set('value');
        $rejected = new DaprCacheItem('rejected')->set('queued');
        $this->pool->saveDeferred($accepted);
        $this->pool->saveDeferred($rejected);
        $rejected->set(new stdClass());
        self::assertFalse($this->pool->commit());
        $rejected->set('repaired');
        self::assertTrue($this->pool->commit());
        self::assertTrue($this->pool->commit());
        self::assertSame(['cache:accepted', 'cache:rejected'], array_column($this->saved(), 'key'));
    }

    public function testNestedResourceIsRejectedBeforeSerializationHooks(): void
    {
        $resource = fopen('php://memory', 'r+');
        try {
            $value = new CacheResourceSentinel($resource);
            $pool = new DaprCachePool($this->state, serializationKey: 'trusted');
            self::assertFalse($pool->save(new DaprCacheItem('resource')->set(['nested' => $value])));
            self::assertFalse($value->serialized);
            self::assertSame([], $this->sidecar->requests);
        } finally {
            fclose($resource);
        }
    }

    public function testGetItemHit(): void
    {
        $this->store('cache:my-key', ['value' => 'stored-value', 'expiration' => null]);

        $item = $this->pool->getItem('my-key');

        $this->assertTrue($item->isHit());
        $this->assertSame('stored-value', $item->get());
    }

    public function testGetItemTreatsStringExpirationAsMiss(): void
    {
        $this->store('cache:my-key', ['value' => 'stale', 'expiration' => '1']);

        $item = $this->pool->getItem('my-key');

        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());
    }

    public function testGetItemTreatsMalformedExpirationAsMiss(): void
    {
        $this->store('cache:my-key', ['value' => 'stale', 'expiration' => 'not-a-timestamp']);

        $item = $this->pool->getItem('my-key');

        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());
    }

    public function testSaveStoresValue(): void
    {
        $item = new DaprCacheItem('my-key');
        $item->set('hello');

        $this->assertTrue($this->pool->save($item));
        $this->assertSame('/v1.0/state/statestore', $this->sidecar->requests[0]->path);
        $this->assertSame(['cache:my-key'], array_column($this->saved(), 'key'));
        $this->assertArrayNotHasKey('metadata', $this->saved()[0]);
        $this->assertSame('hello', $this->pool->getItem('my-key')->get());
    }

    public function testSaveWithTtl(): void
    {
        $item = new DaprCacheItem('my-key');
        $item->set('hello');
        $item->expiresAfter(60);

        $this->pool->save($item);
        $this->assertSame([['ttlInSeconds' => '60']], array_column($this->saved(), 'metadata'));
    }

    public function testSaveRejectsForeignItem(): void
    {
        $this->assertFalse($this->pool->save($this->createStub(\Psr\Cache\CacheItemInterface::class)));
        $this->assertSame([], $this->sidecar->requests);
    }

    public function testHasItemTellsWhetherAnEntryIsStored(): void
    {
        $this->store('cache:present', ['value' => 'v', 'expiration' => null]);

        $this->assertTrue($this->pool->hasItem('present'));
        $this->assertFalse($this->pool->hasItem('missing'));
    }

    public function testDeleteItemDeletesFromStore(): void
    {
        $this->assertTrue($this->pool->deleteItem('my-key'));
        $this->assertSame(['/v1.0/state/statestore/cache%3Amy-key'], $this->deletedPaths());
    }

    public function testDeleteItemsDeletesMultiple(): void
    {
        $this->assertTrue($this->pool->deleteItems(['a', 'b']));
        $this->assertSame(
            ['/v1.0/state/statestore/cache%3Aa', '/v1.0/state/statestore/cache%3Ab'],
            $this->deletedPaths(),
        );
    }

    public function testSaveDeferredAndCommit(): void
    {
        $item = new DaprCacheItem('deferred-key');
        $item->set('later');
        $this->pool->saveDeferred($item);
        $this->assertSame([], $this->sidecar->requests);
        $this->pool->commit();
        $this->assertSame(['cache:deferred-key'], array_column($this->saved(), 'key'));
    }

    public function testSavesCheckTheKeyAndADeferredValueThatCannotBeStoredIsRefusedAtOnce(): void
    {
        self::assertFalse($this->pool->saveDeferred(new DaprCacheItem('object')->set(new stdClass())));
        self::assertTrue($this->pool->commit(), 'Unstorable deferred items must not be queued');
        try {
            $this->pool->save(new DaprCacheItem('../bad')->set('v'));
            self::fail('Invalid key must be rejected');
        } catch (\InvalidArgumentException) {
        }
        try {
            $this->pool->saveDeferred(new DaprCacheItem('../bad')->set('v'));
            self::fail('Invalid key must be rejected');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], $this->sidecar->requests);
    }

    public function testADeferredEntryIsReadBackBeforeItIsCommitted(): void
    {
        $this->pool->saveDeferred(new DaprCacheItem('k')->set('v1'));

        $item = $this->pool->getItem('k');

        self::assertTrue($item->isHit());
        self::assertSame('v1', $item->get());
        self::assertSame([], $this->sidecar->requests);
    }

    public function testASaveSupersedesAnOlderDeferredEntryOfTheSameKey(): void
    {
        $this->pool->saveDeferred(new DaprCacheItem('k')->set('v1'));
        $this->pool->save(new DaprCacheItem('k')->set('v2'));

        self::assertTrue($this->pool->commit());
        self::assertCount(1, $this->saved(), 'The superseded v1 must not follow v2');
        self::assertSame('v2', $this->pool->getItem('k')->get());
    }

    public function testClearReportsFailureWhenPersistedEntriesCannotBeEnumerated(): void
    {
        $item = new DaprCacheItem('k');
        $item->set('v');
        $this->pool->saveDeferred($item);

        self::assertFalse($this->pool->clear());
        $this->pool->commit();
        self::assertSame([], $this->sidecar->requests);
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
        // FakeSidecar would answer the read, so an exception means that the pool refused the key itself.
        $this->expectException(\Psr\Cache\InvalidArgumentException::class);
        $this->pool->getItem($key);
    }

    public function testSavingAnExpiredItemRemovesItInsteadOfStoringItForever(): void
    {
        self::assertTrue($this->pool->save(new DaprCacheItem('a')->set('v')->expiresAfter(-5)));
        self::assertTrue($this->pool->save(new DaprCacheItem('b')->set('v')->expiresAfter(0)));
        $past = new DateInterval('PT5S');
        $past->invert = 1;
        self::assertTrue($this->pool->save(new DaprCacheItem('c')->set('v')->expiresAfter($past)));
        $this->pool->saveDeferred(new DaprCacheItem('d')->set('v')->expiresAt(new DateTimeImmutable('-1 minute')));
        self::assertTrue($this->pool->commit());

        self::assertSame([], $this->saved());
        self::assertSame(
            array_map(static fn(string $key): string => "/v1.0/state/statestore/cache%3A{$key}", ['a', 'b', 'c', 'd']),
            $this->deletedPaths(),
        );
    }

    public function testUntrustedObjectDoesNotWakeUp(): void
    {
        $this->store('cache:wire', [
            'codec' => 1,
            'value' => base64_encode(serialize(new CacheWakeupSentinel())),
            'expiration' => null,
        ]);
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
