<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Lock;

use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\UnlockStatus;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\SidecarUnavailable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\CombinedStore;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Strategy\UnanimousStrategy;

class DaprLockStoreTest extends TestCase
{
    public function testIndependentKeysCannotReleaseOwnership(): void
    {
        foreach ([null, 'namespace'] as $namespace) {
            $owner = null;
            $handler = $this->createStub(LockHandler::class);
            $handler
                ->method('lock')
                ->willReturnCallback(static function (string $store, string $resource, string $token, int $ttl) use (
                    &$owner,
                ): bool {
                    if ($owner !== null) {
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
                $competitor->delete($other);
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
                $competitor->delete($other);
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
            ->with('lockstore', 'test-resource', $this->stringStartsWith('test-owner:'), 300)
            ->willReturn(true);

        $store = new DaprLockStore($lockHandler, 'lockstore', 'test-owner');
        $key = new Key('test-resource');

        $store->save($key);
        $this->assertTrue(true);
    }

    public function testSaveThrowsOnConflicted(): void
    {
        $lockHandler = $this->createStub(LockHandler::class);
        $lockHandler->method('lock')->willReturn(false);

        $this->expectException(LockConflictedException::class);

        $store = new DaprLockStore($lockHandler);
        $store->save(new Key('conflict-resource'));
    }

    public function testDeleteReleasesLock(): void
    {
        $lockHandler = $this->createMock(LockHandler::class);
        $lockHandler
            ->expects($this->once())
            ->method('unlock')
            ->willReturn(\Dapr\Client\UnlockStatus::Success);

        $store = new DaprLockStore($lockHandler);
        $lockHandler->method('lock')->willReturn(true);
        $key = new Key('test-resource');
        $store->save($key);
        $store->delete($key);
        $this->assertTrue(true);
    }

    public function testDeleteThrowsOnUnlockFailure(): void
    {
        $lockHandler = $this->createStub(LockHandler::class);
        $lockHandler->method('unlock')->willReturn(\Dapr\Client\UnlockStatus::InternalError);

        $this->expectException(LockReleasingException::class);
        $this->expectExceptionMessage('status INTERNAL_ERROR');

        $store = new DaprLockStore($lockHandler);
        $lockHandler->method('lock')->willReturn(true);
        $key = new Key('test-resource');
        $store->save($key);
        $store->delete($key);
    }

    public function testExistsReflectsLocalOwnership(): void
    {
        $lockHandler = $this->createStub(LockHandler::class);
        $lockHandler->method('lock')->willReturn(true);
        $lockHandler->method('unlock')->willReturn(\Dapr\Client\UnlockStatus::Success);
        $store = new DaprLockStore($lockHandler);
        $key = new Key('test-resource');

        self::assertFalse($store->exists($key), 'Unacquired key should not report ownership');
        $store->save($key);
        self::assertTrue($store->exists($key));
        $store->delete($key);
        self::assertFalse($store->exists($key), 'Released key should not report ownership');
    }

    public function testALockWhoseAcquisitionGotNoAnswerCanBeReleased(): void
    {
        $owner = null;
        $lock = new LockFactory(new DaprLockStore($this->losingTheFirstAnswer($owner)))->createLock('resource');
        self::assertFailsToAcquire($lock);
        self::assertNotNull($owner, 'The sidecar has granted the lock');
        self::assertFalse($lock->isAcquired());

        $lock->release();

        self::assertNull($owner);
    }

    public function testALockWhoseAcquisitionGotNoAnswerCanBeAcquiredAgain(): void
    {
        $owner = null;
        $lock = new LockFactory(new DaprLockStore($this->losingTheFirstAnswer($owner)))->createLock('resource');
        self::assertFailsToAcquire($lock);

        self::assertTrue($lock->acquire());
        self::assertTrue($lock->isAcquired());
    }

    public function testAnAcquisitionThatWasNeverSentLeavesNothingToRelease(): void
    {
        $handler = $this->createMock(LockHandler::class);
        $handler->method('lock')->willThrowException(new ConnectionFailed('refused'));
        $handler->expects($this->never())->method('unlock');
        $lock = new LockFactory(new DaprLockStore($handler))->createLock('resource');
        self::assertFailsToAcquire($lock);

        $lock->release();
    }

    public function testAKeyOfVersion1KeepsItsTokenWhenAnAcquisitionGetsNoAnswer(): void
    {
        $handler = $this->createMock(LockHandler::class);
        $handler->method('lock')->willThrowException(new SidecarUnavailable('The answer got lost'));
        $handler
            ->expects($this->once())
            ->method('unlock')
            ->with('lockstore', 'legacy', 'legacy-owner')
            ->willReturn(UnlockStatus::Success);
        $key = new Key('legacy');
        $key->setState(DaprLockStore::class, 'legacy-owner');
        $key->setState(DaprLockStore::class . '.acquired', true);
        $lock = new LockFactory(new DaprLockStore($handler))->createLockFromKey($key, autoRelease: false);

        try {
            $lock->acquire();
            self::fail('The acquisition should fail');
        } catch (LockAcquiringException) {
            $lock->release();
        }
    }

    public function testAnExpiredLeaseCanBeReleasedAfterAConflict(): void
    {
        $tokens = [];
        $handler = $this->createMock(LockHandler::class);
        $handler->method('lock')->willReturnCallback(static function (string $store, string $resource, string $token) use (
            &$tokens,
        ): bool {
            $tokens[] = $token;

            return count($tokens) === 1; // the first lease ends later in Dapr than by the clock of the app
        });
        $handler->expects($this->once())->method('unlock')->willReturnCallback(
            static function (string $store, string $resource, string $token) use (&$tokens): UnlockStatus {
                self::assertSame($tokens[0], $token);

                return UnlockStatus::Success;
            },
        );
        $store = new DaprLockStore($handler, leaseSeconds: 1);
        $key = new Key('resource');
        $store->save($key);
        usleep(1_010_000);

        try {
            $store->save($key);
            self::fail('Dapr still holds the first lease');
        } catch (LockConflictedException) {
            $store->delete($key);
        }
    }

    /**
     * A sidecar that grants locks, but whose first answer does not arrive.
     */
    private function losingTheFirstAnswer(?string &$owner): LockHandler
    {
        $handler = $this->createMock(LockHandler::class);
        $calls = 0;
        $handler->method('lock')->willReturnCallback(static function (string $store, string $resource, string $token) use (
            &$owner,
            &$calls,
        ): bool {
            if ($owner !== null) {
                return false;
            }
            $owner = $token;

            return ++$calls > 1 ? true : throw new SidecarUnavailable('The answer got lost');
        });
        $handler->method('unlock')->willReturnCallback(static function (string $store, string $resource, string $token) use (
            &$owner,
        ): UnlockStatus {
            if ($owner !== $token) {
                return UnlockStatus::LockBelongsToOthers;
            }
            $owner = null;

            return UnlockStatus::Success;
        });

        return $handler;
    }

    private static function assertFailsToAcquire(\Symfony\Component\Lock\LockInterface $lock): void
    {
        try {
            $lock->acquire();
            self::fail('The acquisition should fail');
        } catch (LockAcquiringException) {
            self::assertFalse($lock->isAcquired());
        }
    }

    public function testLegacyKeyCanStillReleaseItsLease(): void
    {
        $handler = $this->createMock(LockHandler::class);
        $handler
            ->expects($this->once())
            ->method('unlock')
            ->with('lockstore', 'legacy', 'legacy-owner')
            ->willReturn(UnlockStatus::Success);
        $key = new Key('legacy');
        $key->setState(DaprLockStore::class, 'legacy-owner');
        $key->setState(DaprLockStore::class . '.acquired', true);
        $store = new DaprLockStore($handler);

        $restored = unserialize(serialize($key));
        self::assertInstanceOf(Key::class, $restored);
        $store->delete($restored);
        $store->delete($restored);
        self::assertFalse($store->exists($restored));
    }

    public function testUnacknowledgedReleaseCannotClaimTheSuccessorsLease(): void
    {
        $owner = null;
        $unlockTokens = [];
        $handler = $this->createMock(LockHandler::class);
        $handler
            ->expects($this->exactly(2))
            ->method('lock')
            ->willReturnCallback(static function (string $store, string $resource, string $token, int $ttl) use (
                &$owner,
            ): bool {
                self::assertNull($owner);
                $owner = $token;
                return true;
            });
        $handler
            ->expects($this->exactly(2))
            ->method('unlock')
            ->willReturnCallback(static function (string $store, string $resource, string $token) use (
                &$owner,
                &$unlockTokens,
            ): UnlockStatus {
                $unlockTokens[] = $token;
                if ($owner !== $token) {
                    return UnlockStatus::LockBelongsToOthers;
                }
                $owner = null;
                throw new \RuntimeException('Unlock response lost after applying the release');
            });

        $factory = new LockFactory(new DaprLockStore($handler));
        $key = new Key('resource');
        $original = $factory->createLockFromKey($key, autoRelease: false);
        self::assertTrue($original->acquire());
        $originalToken = $owner;
        try {
            $original->release();
            self::fail('The unlock response was lost');
        } catch (LockReleasingException $exception) {
            self::assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
        }

        $successor = $factory->createLock('resource', autoRelease: false);
        self::assertTrue($successor->acquire());
        $successorToken = $owner;
        self::assertNotSame($originalToken, $successorToken);
        self::assertFalse($original->isAcquired());
        foreach ([$original->acquire(...), $original->refresh(...)] as $operation) {
            try {
                $operation();
                self::fail('An unconfirmed release must prevent local ownership claims');
            } catch (LockAcquiringException) {
            }
        }

        $restored = unserialize(serialize($key));
        self::assertInstanceOf(Key::class, $restored);
        new LockFactory(new DaprLockStore($handler))
            ->createLockFromKey($restored)
            ->release();
        self::assertSame([$originalToken, $originalToken], $unlockTokens);
        self::assertSame($successorToken, $owner);
        self::assertTrue($successor->isAcquired());
    }

    public function testSerializedKeyCanReleaseThroughAnEquivalentStore(): void
    {
        $token = null;
        $acquirer = $this->createMock(LockHandler::class);
        $acquirer
            ->expects($this->once())
            ->method('lock')
            ->willReturnCallback(static function (string $store, string $resource, string $owner, int $ttl) use (
                &$token,
            ): bool {
                $token = $owner;
                return true;
            });
        $releaseHandler = $this->createMock(LockHandler::class);
        $releaseHandler
            ->expects($this->once())
            ->method('unlock')
            ->willReturnCallback(static function (string $store, string $resource, string $owner) use (
                &$token,
            ): UnlockStatus {
                self::assertSame($token, $owner);
                return UnlockStatus::Success;
            });
        $key = new Key('resource');
        $factory = new LockFactory(new DaprLockStore($acquirer));
        self::assertTrue($factory->createLockFromKey($key, autoRelease: false)->acquire());

        $restored = unserialize(serialize($key));
        self::assertInstanceOf(Key::class, $restored);
        $factory = new LockFactory(new DaprLockStore($releaseHandler));
        $lock = $factory->createLockFromKey($restored);
        self::assertTrue($lock->isAcquired());
        $lock->release();
        self::assertFalse($lock->isAcquired());
    }

    public static function storeModes(): iterable
    {
        yield 'direct' => [false];
        yield 'combined' => [true];
    }

    #[DataProvider('storeModes')]
    public function testSymfonyLifecycle(bool $combined): void
    {
        $owners = [];
        $handler = $this->createMock(LockHandler::class);
        $handler
            ->expects($this->exactly($combined ? 4 : 2))
            ->method('lock')
            ->willReturnCallback(static function (string $store, string $resource, string $token, int $ttl) use (
                &$owners,
            ): bool {
                self::assertSame(300, $ttl);
                if (isset($owners[$store])) {
                    return false;
                }
                $owners[$store] = $token;
                return true;
            });
        $handler
            ->expects($this->exactly($combined ? 4 : 2))
            ->method('unlock')
            ->willReturnCallback(static function (string $store, string $resource, string $token) use (
                &$owners,
            ): UnlockStatus {
                self::assertSame($owners[$store], $token);
                unset($owners[$store]);
                return UnlockStatus::Success;
            });
        $store = new DaprLockStore($handler);
        $factory = new LockFactory(
            $combined
                ? new CombinedStore([$store, new DaprLockStore($handler, 'second')], new UnanimousStrategy())
                : $store,
        );

        $lock = $factory->createLock('resource');
        $lock->release();
        self::assertTrue($lock->acquire());
        self::assertTrue($lock->acquire());
        self::assertTrue($lock->isAcquired());
        $lock->refresh(600);
        self::assertGreaterThan(0, $lock->getRemainingLifetime());
        self::assertLessThan(300, $lock->getRemainingLifetime());
        $lock->release();
        self::assertSame([], $owners);

        self::assertTrue($lock->acquire());
        $lock->refresh(0.001);
        usleep(2_000);
        self::assertTrue($lock->isExpired());
        unset($lock);
        self::assertSame([], $owners);
    }

    #[DataProvider('storeModes')]
    public function testLateAcquisitionIsReleased(bool $combined): void
    {
        $handler = $this->createMock(LockHandler::class);
        $handler
            ->expects($this->once())
            ->method('lock')
            ->willReturnCallback(static function (string $store, string $resource, string $token, int $ttl): bool {
                self::assertSame(1, $ttl);
                usleep(1_020_000);
                return true;
            });
        $handler->expects($this->once())->method('unlock')->willReturn(UnlockStatus::Success);
        $store = new DaprLockStore($handler, leaseSeconds: 1);
        $factory = new LockFactory($combined ? new CombinedStore([$store], new UnanimousStrategy()) : $store);
        $lock = $factory->createLock('late');

        $this->expectException(LockAcquiringException::class);
        $lock->acquire();
    }

    public function testCombinedStoreKeepsSameNamedBackendsIndependentAcrossSerialization(): void
    {
        $owners = [];
        $handlers = [];
        foreach (['east', 'west'] as $identity) {
            $handler = $this->createMock(LockHandler::class);
            $handler
                ->expects($this->once())
                ->method('lock')
                ->willReturnCallback(static function (string $store, string $resource, string $token, int $ttl) use (
                    $identity,
                    &$owners,
                ): bool {
                    $owners[$identity] = $token;
                    return true;
                });
            $handler
                ->expects($this->once())
                ->method('unlock')
                ->willReturnCallback(static function (string $store, string $resource, string $token) use (
                    $identity,
                    &$owners,
                ): UnlockStatus {
                    self::assertSame($owners[$identity], $token);
                    return UnlockStatus::Success;
                });
            $handlers[$identity] = $handler;
        }
        $factoryFor = static function (array $handlers): LockFactory {
            $stores = [];
            foreach ($handlers as $identity => $handler) {
                $stores[] = new DaprLockStore($handler, storeIdentity: $identity);
            }
            return new LockFactory(new CombinedStore($stores, new UnanimousStrategy()));
        };

        $key = new Key('resource');
        self::assertTrue($factoryFor($handlers)->createLockFromKey($key, autoRelease: false)->acquire());
        self::assertNotSame($owners['east'], $owners['west']);
        $restored = unserialize(serialize($key));
        self::assertInstanceOf(Key::class, $restored);
        $factoryFor(array_reverse($handlers, preserve_keys: true))->createLockFromKey($restored)->release();
    }

    public static function uncertainCombinedReleases(): iterable
    {
        yield 'original lease still held' => [false];
        yield 'successor acquired after remote expiry' => [true];
    }

    #[DataProvider('uncertainCombinedReleases')]
    public function testCombinedReleaseCanBeRetriedWithTheOriginalToken(bool $successorAcquired): void
    {
        $tokens = [];
        $owner = null;
        $handler = $this->createMock(LockHandler::class);
        $handler
            ->expects($this->once())
            ->method('lock')
            ->willReturnCallback(static function (string $store, string $resource, string $token, int $ttl) use (
                &$owner,
            ): bool {
                $owner = $token;
                return true;
            });
        $handler
            ->expects($this->exactly(2))
            ->method('unlock')
            ->willReturnCallback(static function (string $store, string $resource, string $token) use (
                &$owner,
                &$tokens,
            ): UnlockStatus {
                $tokens[] = $token;
                if (count($tokens) === 1) {
                    throw new \RuntimeException('Unlock request did not reach Dapr');
                }
                if ($owner !== $token) {
                    return UnlockStatus::LockBelongsToOthers;
                }
                $owner = null;
                return UnlockStatus::Success;
            });
        $member = new DaprLockStore($handler);
        $factory = new LockFactory(new CombinedStore([$member, new InMemoryStore()], new UnanimousStrategy()));
        $key = new Key('resource');
        $lock = $factory->createLockFromKey($key);
        self::assertTrue($lock->acquire());
        $originalToken = $owner;

        // Symfony's CombinedStore logs and swallows the member exception.
        $lock->release();
        self::assertSame([$originalToken], $tokens);
        self::assertSame($originalToken, $owner);
        self::assertFalse($member->exists($key));
        self::assertFalse($lock->isAcquired());

        if ($successorAcquired) {
            $owner = 'successor';
        }
        $lock->release();
        self::assertSame([$originalToken, $originalToken], $tokens);
        self::assertSame($successorAcquired ? 'successor' : null, $owner);

        $lock->release();
    }

    public function testCombinedStoreRollsBackOnlySuccessfulAcquisitions(): void
    {
        $handler = $this->createMock(LockHandler::class);
        $handler->expects($this->exactly(2))->method('lock')->willReturnOnConsecutiveCalls(true, false);
        $handler->expects($this->once())->method('unlock')->willReturn(UnlockStatus::Success);
        $factory = new LockFactory(new CombinedStore([
            new DaprLockStore($handler, storeIdentity: 'first'),
            new DaprLockStore($handler, storeIdentity: 'second'),
        ], new UnanimousStrategy()));

        self::assertFalse($factory->createLock('conflict')->acquire());
    }
}
