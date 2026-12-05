<?php

declare(strict_types=1);

use Dapr\Bridge\Symfony\Cache\DaprCacheItem;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;

/**
 * Tasks sharing one cache pool while a commit waits for the sidecar.
 */
final class CachePoolConcurrencyTest extends TestCase
{
    private VirtualSidecar $sidecar;
    private DaprCachePool $pool;

    #[\Override]
    protected function setUp(): void
    {
        $this->sidecar = new VirtualSidecar();
        Scheduler::get()->attach($this->sidecar);
        $this->pool = new DaprCachePool(new StateHandler($this->sidecar));
    }

    public function testAnEntryQueuedWhileACommitWaitsIsNotDroppedByIt(): void
    {
        $pool = $this->pool;
        $pool->saveDeferred(new DaprCacheItem('k')->set('old'));

        Concurrent::all(
            static fn(): bool => $pool->commit(),
            static fn(): bool => $pool->saveDeferred(new DaprCacheItem('k')->set('new')),
        );
        $pool->commit();

        self::assertCount(2, $this->sidecar->bodies, 'the newer entry was sent by the next commit');
        self::assertStringContainsString($this->encoded('old'), $this->sidecar->bodies[0]);
        self::assertStringContainsString($this->encoded('new'), $this->sidecar->bodies[1]);
    }

    public function testACommitDoesNotSendAnEntryThatWasDeletedWhileItWaited(): void
    {
        $pool = $this->pool;
        $pool->saveDeferred(new DaprCacheItem('k1')->set('one'));
        $pool->saveDeferred(new DaprCacheItem('k2')->set('two'));

        Concurrent::all(static fn(): bool => $pool->commit(), static fn(): bool => $pool->deleteItem('k2'));

        $sent = implode("\n", $this->sidecar->bodies);
        self::assertStringContainsString('cache:k1', $sent);
        self::assertStringNotContainsString('cache:k2', $sent, 'the deleted entry stayed unsent');
    }

    private function encoded(string $value): string
    {
        return base64_encode(serialize($value));
    }
}
