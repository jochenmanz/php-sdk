<?php

declare(strict_types=1);

use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Client\Handlers\LockHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;

class DaprLockStoreTest extends TestCase
{
    public function testIndependentKeysCannotReleaseOwnership(): void
    {
        foreach ([null, 'namespace'] as $namespace) {
            $owner = null;
            $handler = $this->createMock(LockHandler::class);
            $handler
                ->method('lock')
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
                ): \Dapr\Client\UnlockStatus {
                    if ($owner !== $token) {
                        return \Dapr\Client\UnlockStatus::LockBelongsToOthers;
                    }
                    $owner = null;
                    return \Dapr\Client\UnlockStatus::Success;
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
            ->method('lock')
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
        $lockHandler->method('lock')->willReturn(false);

        $this->expectException(LockConflictedException::class);

        $store = new DaprLockStore($lockHandler);
        $store->save(new Key('conflict-resource'));
    }

    public function testDeleteReleasesLock(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->expects($this->once())->method('unlock')->willReturn(\Dapr\Client\UnlockStatus::Success);

        $store = new DaprLockStore($lockHandler);
        $lockHandler->method('lock')->willReturn(true);
        $key = new Key('test-resource');
        $store->save($key);
        $store->delete($key);
        $this->assertTrue(true);
    }

    public function testDeleteThrowsOnUnlockFailure(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->method('unlock')->willReturn(\Dapr\Client\UnlockStatus::LockBelongsToOthers);

        $this->expectException(LockReleasingException::class);
        $this->expectExceptionMessage('status LOCK_BELONGS_TO_OTHERS');

        $store = new DaprLockStore($lockHandler);
        $lockHandler->method('lock')->willReturn(true);
        $key = new Key('test-resource');
        $store->save($key);
        $store->delete($key);
    }

    public function testPutOffExpirationRefreshesLock(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $calls = [];
        $lockHandler->expects($this->exactly(2))->method('lock')->willReturnCallback(
            static function (string $store, string $resource, string $owner, int $ttl) use (&$calls): bool {
                $calls[] = [$store, $resource, $owner, $ttl];
                return true;
            },
        );

        $store = new DaprLockStore($lockHandler);
        $key = new Key('test-resource');

        $store->save($key);
        $store->putOffExpiration($key, 60.0);
        self::assertSame($calls[0][2], $calls[1][2]);
        self::assertSame([$calls[0][0], 'test-resource', $calls[0][2], 60], $calls[1]);
    }

    public function testExistsReflectsLocalOwnership(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->method('lock')->willReturn(true);
        $lockHandler->method('unlock')->willReturn(\Dapr\Client\UnlockStatus::Success);
        $store = new DaprLockStore($lockHandler);
        $key = new Key('test-resource');

        self::assertFalse($store->exists($key), 'a key that never acquired owns nothing');
        $store->save($key);
        self::assertTrue($store->exists($key));
        $store->delete($key);
        self::assertFalse($store->exists($key), 'a released key owns nothing');
    }

    public function testExistsIsFalseOnceTheKeyLifetimeRanOut(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->method('lock')->willReturn(true);
        $store = new DaprLockStore($lockHandler);
        $key = new Key('test-resource');
        $store->save($key);
        self::assertTrue($store->exists($key));

        $key->reduceLifetime(-1);

        self::assertFalse($store->exists($key));
    }

    public function testReleaseThroughSymfonyLockSucceeds(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler->method('lock')->willReturn(true);
        $lockHandler->expects($this->once())->method('unlock')->willReturn(\Dapr\Client\UnlockStatus::Success);
        $lock = new LockFactory(new DaprLockStore($lockHandler))->createLock('test-resource', autoRelease: false);

        self::assertTrue($lock->acquire());
        $lock->release();

        self::assertFalse($lock->isAcquired());
    }

    public function testFailedReacquireKeepsOwnershipBecauseTheOwnerMayStillHoldTheLock(): void
    {
        $answers = [true, false];
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler
            ->method('lock')
            ->willReturnCallback(static function () use (&$answers): bool {
                return array_shift($answers);
            });
        $store = new DaprLockStore($lockHandler);
        $key = new Key('test-resource');
        $store->save($key);

        try {
            $store->save($key);
            self::fail('The second save must conflict');
        } catch (LockConflictedException) {
        }

        self::assertTrue($store->exists($key));
    }
}
