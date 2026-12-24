<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Cache;

use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\RecordedRequest;
use Dapr\Tests\Mocks\VirtualSidecar;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class DaprCachePoolTest extends TestCase
{
    private const string STORE = '/v1.0/state/statestore';

    private FakeSidecar $sidecar;
    private DaprCachePool $pool;
    private TestHandler $log;

    #[\Override]
    protected function setUp(): void
    {
        $this->sidecar = new FakeSidecar();
        $this->pool = new DaprCachePool($this->sidecar->client()->state);
        $this->log = new TestHandler();
        $this->pool->setLogger(new Logger('cache', [$this->log]));
    }

    /** @return iterable<string, array{\Closure(DaprCachePool): CacheInterface, \Closure(ItemInterface): mixed}> */
    public static function computations(): iterable
    {
        $itself = static fn(DaprCachePool $pool): CacheInterface => $pool;
        yield 'for ever' => [$itself, static fn(): string => 'computed'];
        // Symfony wraps a value that has an expiry or tags into an object.
        yield 'with an expiry' => [$itself, static fn(ItemInterface $item): string => $item->expiresAfter(60) ? 'computed' : ''];
        yield 'with a tag' => [
            static fn(DaprCachePool $pool): CacheInterface => new TagAwareAdapter($pool),
            static fn(ItemInterface $item): string => $item->tag('prices') ? 'computed' : '',
        ];
        yield 'in the namespace of an app' => [
            static fn(DaprCachePool $pool): CacheInterface => $pool->withSubNamespace('Tq+x9-Ab1c'),
            static fn(): string => 'computed',
        ];
    }

    /**
     * @param \Closure(DaprCachePool): CacheInterface $cacheOn
     * @param \Closure(ItemInterface): mixed $compute
     */
    #[DataProvider('computations')]
    public function testAValueIsComputedOnce(\Closure $cacheOn, \Closure $compute): void
    {
        $computed = 0;
        $values = [];
        for ($request = 0; $request < 2; ++$request) {
            $cache = $cacheOn(new DaprCachePool($this->sidecar->client()->state));
            $values[] = $cache->get('price', static function (ItemInterface $item) use ($compute, &$computed): mixed {
                ++$computed;

                return $compute($item);
            });
        }

        self::assertSame(['computed', 'computed'], $values);
        self::assertSame(1, $computed);
    }

    public function testAnInvalidatedTagRemovesItsValues(): void
    {
        $cache = new TagAwareAdapter($this->pool, knownTagVersionsTtl: 0);
        $cache->get('price', static fn(ItemInterface $item): int => $item->tag('prices') ? 1 : 0);

        $cache->invalidateTags(['prices']);

        self::assertSame(2, $cache->get('price', static fn(): int => 2));
    }

    public function testWithoutASidecarEveryReadIsAMissAndEveryWriteReportsAFailure(): void
    {
        $refused = new SidecarUnavailable('The Dapr sidecar could not be reached');
        $this->sidecar->respond('GET', self::STORE . '/cache%3Aprice', $refused);
        $this->sidecar->respond('DELETE', self::STORE . '/cache%3Aprice', $refused);
        $this->sidecar->respond('POST', self::STORE, $refused);
        $item = $this->pool->getItem('price')->set(5);

        self::assertFalse($item->isHit());
        self::assertFalse($this->pool->hasItem('price'));
        self::assertFalse(iterator_to_array($this->pool->getItems(['price']))['price']->isHit());
        self::assertFalse($this->pool->save($item));
        self::assertFalse($this->pool->deleteItem('price'));
        self::assertSame('computed', $this->pool->get('price', static fn(): string => 'computed'));
        self::assertTrue($this->log->hasWarningThatContains('The Dapr sidecar could not be reached'));
    }

    public function testACommitThatFailsForOneValueStoresTheOthers(): void
    {
        $this->sidecar->respondOnce('POST', self::STORE, new Response(500));
        foreach (['a' => 1, 'object' => new \stdClass(), 'b' => 2] as $key => $value) {
            $this->pool->saveDeferred($this->pool->getItem($key)->set($value));
        }

        self::assertFalse($this->pool->commit());

        $hits = array_map(static fn(ItemInterface $item): bool => $item->isHit(), iterator_to_array($this->pool->getItems(['a', 'object', 'b'])));
        self::assertEquals(['a' => true, 'object' => false, 'b' => true], $hits);
    }

    public function testATaskThatIsCancelledWhileItReadsTheCacheStops(): void
    {
        $sidecar = new VirtualSidecar(['cache:slow' => 5]);
        Scheduler::get()->attach($sidecar);
        $pool = new DaprCachePool(new StateHandler($sidecar));
        $computed = false;

        $first = Concurrent::race(
            static function () use ($pool, &$computed): string {
                return $pool->get('slow', static function () use (&$computed): string {
                    $computed = true;

                    return 'slow';
                });
            },
            static fn(): string => $pool->getItem('fast')->isHit() ? 'hit' : 'fast',
        );

        self::assertSame('fast', $first);
        self::assertFalse($computed, 'The loser of the race went on after its cancellation');
    }

    public function testTheStoreIsToldWhenAnEntryExpires(): void
    {
        $this->pool->save($this->pool->getItem('price')->set(5)->expiresAfter(60));
        $this->pool->save($this->pool->getItem('name')->set('for ever'));

        self::assertSame(['ttlInSeconds' => '60'], $this->requests('POST')[0]->json()[0]['metadata']);
        self::assertArrayNotHasKey('metadata', $this->requests('POST')[1]->json()[0]);
    }

    public function testATaggedPoolWithADefaultLifetimeKeepsItsTagsForEver(): void
    {
        $cache = new TagAwareAdapter(new ProxyAdapter($this->pool, 'app', 60));

        $cache->get('price', static fn(ItemInterface $item): int => $item->tag('prices') ? 5 : 0);

        $lifetimes = [];
        foreach ($this->requests('POST') as $request) {
            foreach ($request->json() as $entry) {
                $lifetimes[$entry['key']] = $entry['metadata']['ttlInSeconds'] ?? null;
            }
        }
        self::assertEquals(['cache:app:price' => '60', "cache:app:prices\x01tags\x01" => null], $lifetimes);
    }

    public function testAKeyThatIsAskedForTwiceDoesNotHideTheOthers(): void
    {
        $this->pool->get('a', static fn(): int => 1);
        $this->pool->get('b', static fn(): int => 2);

        $items = iterator_to_array($this->pool->getItems(['a', 'a', 'b']));

        self::assertSame(['a' => 1, 'b' => 2], array_map(static fn(ItemInterface $item): mixed => $item->get(), $items));
    }

    public function testAnEntryThatHasExpiredAlreadyIsDeletedInsteadOfStoredForEver(): void
    {
        self::assertTrue($this->pool->save($this->pool->getItem('price')->set(5)->expiresAfter(-5)));

        self::assertSame([], $this->requests('POST'));
        self::assertSame([self::STORE . '/cache%3Aprice'], array_column($this->requests('DELETE'), 'path'));
    }

    public function testDeletedEntriesAreMisses(): void
    {
        foreach (['a', 'b', '7'] as $key) {
            $this->pool->save($this->pool->getItem($key)->set($key));
        }

        self::assertTrue($this->pool->deleteItems(['a', '7']));

        self::assertSame(
            [false, true, false],
            array_map($this->pool->hasItem(...), ['a', 'b', '7']),
        );
    }

    /** As `cache:pool:clear` does during a deployment, while other processes go on. */
    public function testAClearedPoolIsEmptyForEveryRequestThatFollows(): void
    {
        $this->pool->get('price', static fn(): int => 5);

        self::assertTrue($this->anotherProcess()->clear());

        $this->pool->reset(); // what Symfony does between two requests
        self::assertSame(6, $this->pool->get('price', static fn(): int => 6));
        self::assertSame(6, $this->anotherProcess()->get('price', static fn(): int => 7));
    }

    public function testClearingOnePoolEmptiesTheOthersOnTheSameStoreAtOnce(): void
    {
        $prices = new ProxyAdapter($this->pool, 'prices');
        $products = new ProxyAdapter($this->pool, 'products');
        $products->get('pen', static fn(): string => 'old');

        self::assertTrue($prices->clear());

        self::assertSame('new', $products->get('pen', static fn(): string => 'new'));
    }

    public function testWhatIsDeletedWhileAnotherTaskReadsIsGone(): void
    {
        $sidecar = new VirtualSidecar(answers: static fn(string $path): ?array => str_ends_with($path, '%3Aversion') ? [200, '"v1:"'] : null);
        Scheduler::get()->attach($sidecar);
        $pool = new DaprCachePool(new StateHandler($sidecar));

        Concurrent::all(static fn() => $pool->getItem('other'), static fn() => $pool->deleteItem('price'));

        self::assertContains('cache:v1:price', $sidecar->requested);
    }

    /** Otherwise the caller believes that an outdated price is gone. */
    public function testADeleteFailsIfItCannotTellWhichEntryIsMeant(): void
    {
        $this->pool->get('price', static fn(): int => 5);
        $this->anotherProcess()->clear();
        $refused = new SidecarUnavailable('The Dapr sidecar could not be reached');
        $pool = $this->anotherProcess();
        $this->sidecar->respond('GET', self::STORE . '/cache%3A%3Aversion', $refused);
        $this->sidecar->respond('POST', self::STORE, $refused);

        self::assertFalse($pool->deleteItem('price'));
        self::assertFalse($pool->clear());
    }

    private function anotherProcess(): DaprCachePool
    {
        return new DaprCachePool($this->sidecar->client()->state);
    }

    /** @return list<RecordedRequest> */
    private function requests(string $method): array
    {
        return array_values(array_filter(
            $this->sidecar->requests,
            static fn(RecordedRequest $request): bool => $request->method === $method,
        ));
    }
}
