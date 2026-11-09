<?php

declare(strict_types=1);

use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Client\Handlers\LockHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;

class DaprLockStoreTest extends TestCase
{
    public function testSaveAcquiresLock(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->expects($this->once())
            ->method('tryLock')
            ->with('lockstore', 'test-resource', 'test-owner', 30)
            ->willReturn(true);

        $store = new DaprLockStore($lockHandler, 'lockstore', 'test-owner');
        $key = new Key('test-resource');

        $store->save($key);
        $this->assertTrue(true);
    }

    public function testSaveThrowsOnConflicted(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->method('tryLock')->willReturn(false);

        $this->expectException(LockConflictedException::class);

        $store = new DaprLockStore($lockHandler);
        $store->save(new Key('conflict-resource'));
    }

    public function testDeleteReleasesLock(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->expects($this->once())
            ->method('unlock')
            ->willReturn('SUCCESS');

        $store = new DaprLockStore($lockHandler);
        $store->delete(new Key('test-resource'));
        $this->assertTrue(true);
    }

    public function testDeleteThrowsOnUnlockFailure(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->method('unlock')->willReturn('LOCK_BELONGS_TO_OTHERS');

        $this->expectException(LockReleasingException::class);
        $this->expectExceptionMessage('status LOCK_BELONGS_TO_OTHERS');

        $store = new DaprLockStore($lockHandler);
        $store->delete(new Key('test-resource'));
    }

    public function testPutOffExpirationRefreshesLock(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->expects($this->once())
            ->method('tryLock')
            ->willReturn(true);

        $store = new DaprLockStore($lockHandler);
        $key = new Key('test-resource');

        $store->putOffExpiration($key, 60.0);
        $this->assertTrue(true);
    }

    public function testExistsThrows(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $store = new DaprLockStore($lockHandler);

        $this->expectException(LockAcquiringException::class);
        $store->exists(new Key('test-resource'));
    }
}
