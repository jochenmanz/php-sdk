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
    public function testIndependentKeysCannotReleaseOwnership(): void
    {
        foreach ([null, 'namespace'] as $namespace) {
            $owner = null;
            $handler = $this->createMock(LockHandler::class);
            $handler
                ->method('tryLock')
                ->willReturnCallback(static function (string $store, string $resource, string $token, int $ttl) use (
                    &$owner,
                ): bool {
                    if ($owner !== null && $owner !== $token) {
                        return false;
                    }
                    $owner = $token;
                    return true;
                });
            $handler
                ->method('unlock')
                ->willReturnCallback(static function (string $store, string $resource, string $token) use (
                    &$owner,
                ): string {
                    if ($owner !== $token) {
                        return 'LOCK_BELONGS_TO_OTHERS';
                    }
                    $owner = null;
                    return 'SUCCESS';
                });
            $store = new DaprLockStore($handler, 'lockstore', $namespace);
            $key = new Key('resource');
            $store->save($key);
            $token = $owner;
            $store->putOffExpiration($key, 60);
            self::assertSame($token, $owner);
            foreach ([$store, new DaprLockStore($handler, 'lockstore', $namespace)] as $competitor) {
                $other = new Key('resource');
                try {
                    $competitor->delete($other);
                    self::fail('Unacquired key released lock');
                } catch (LockReleasingException) {
                }
                try {
                    $competitor->putOffExpiration($other, 60);
                    self::fail('Unacquired key refreshed lock');
                } catch (LockAcquiringException) {
                }
                try {
                    $competitor->save($other);
                    self::fail('Independent key acquired owned lock');
                } catch (LockConflictedException) {
                }
                try {
                    $competitor->delete($other);
                    self::fail('Rejected acquisition granted release ownership');
                } catch (LockReleasingException) {
                }
                try {
                    $competitor->putOffExpiration($other, 60);
                    self::fail('Rejected acquisition granted refresh ownership');
                } catch (LockAcquiringException) {
                }
                self::assertSame($token, $owner);
            }
            $store->delete($key);
            self::assertNull($owner);
        }
    }

    public function testSaveAcquiresLock(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler
            ->expects($this->once())
            ->method('tryLock')
            ->with('lockstore', 'test-resource', $this->stringStartsWith('test-owner:'), 30)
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
        $lockHandler->expects($this->once())->method('unlock')->willReturn('SUCCESS');

        $store = new DaprLockStore($lockHandler);
        $lockHandler->method('tryLock')->willReturn(true);
        $key = new Key('test-resource');
        $store->save($key);
        $store->delete($key);
        $this->assertTrue(true);
    }

    public function testDeleteThrowsOnUnlockFailure(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->method('unlock')->willReturn('LOCK_BELONGS_TO_OTHERS');

        $this->expectException(LockReleasingException::class);
        $this->expectExceptionMessage('status LOCK_BELONGS_TO_OTHERS');

        $store = new DaprLockStore($lockHandler);
        $lockHandler->method('tryLock')->willReturn(true);
        $key = new Key('test-resource');
        $store->save($key);
        $store->delete($key);
    }

    public function testPutOffExpirationRefreshesLock(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->expects($this->exactly(2))->method('tryLock')->willReturn(true);

        $store = new DaprLockStore($lockHandler);
        $key = new Key('test-resource');

        $store->save($key);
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
