<?php

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\Actors\Internal\Caches\KeyNotFound;
use Dapr\Actors\Internal\Caches\MemoryCache;

require_once __DIR__.'/DaprTests.php';

/**
 * Class ActorStateTest
 */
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
        $cache = new FileCache(new ActorReference('test', '123'), 'state-test');
        $this->assertKeyNotExist($cache, 'test');

        $cache->setKey('test', 'test');
        $this->assertSame('test', $cache->getKey('test'));
        $cache->evict('test');
        $this->assertKeyNotExist($cache, 'test');
        $cache->setKey('test', 'test');
        $cache->reset();
        $this->assertKeyNotExist($cache, 'test');
    }
}
