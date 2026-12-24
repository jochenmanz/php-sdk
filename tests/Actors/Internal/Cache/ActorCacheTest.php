<?php

declare(strict_types=1);

namespace Dapr\Tests\Actors\Internal\Cache;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\Cache\CacheInterface;
use Dapr\Tests\Mocks\FileCache;
use Dapr\Exceptions\Internal\KeyNotFound;
use Dapr\Actors\Internal\Cache\MemoryCache;
use Dapr\Tests\DaprTests;

class ActorCacheTest extends DaprTests {
    public function testNoCache() {
        $cache = new MemoryCache(new ActorReference('',''),'');
        $cache->setKey('test', 'test');
        $this->assertSame('test', $cache->getKey('test'));
        $this->expectException(KeyNotFound::class);
        $cache->getKey('failure');
    }

    public function assertKeyNotExist(CacheInterface $cache, string $key): void {
        try {
            $cache->getKey($key);
            $this->assertTrue(false);
        } catch(KeyNotFound) {
            $this->assertTrue(true);
        }
    }

    public function testReadWriteCacheOnSameInstance() {
        $id = bin2hex(random_bytes(8));
        $cache = new FileCache(new ActorReference($id, 'test'), 'state-test');
        try {
            $this->assertKeyNotExist($cache, 'test');

            $cache->setKey('test', 'test');
            $this->assertSame('test', $cache->getKey('test'));
            $cache->evict('test');
            $this->assertKeyNotExist($cache, 'test');
            $cache->setKey('test', 'test');
            $cache->reset();
            $this->assertKeyNotExist($cache, 'test');
        } finally {
            $cache->clearActor('test', $id);
        }
    }
}
