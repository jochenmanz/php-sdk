<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Lock;

use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\RecordedRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\CombinedStore;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Strategy\UnanimousStrategy;

/**
 * A sidecar with a lock store: a resource has one owner, and only that owner can release it.
 */
final class LockSidecar
{
    /** @var array<string, string> the token that holds each resource */
    public array $owners = [];

    public readonly FakeSidecar $api;

    public LockHandler $handler {
        get => $this->api->client()->lock;
    }

    public function __construct(
        private readonly string $store = 'lockstore',
    ) {
        $this->api = new FakeSidecar()
            ->respond('POST', $this->path('lock'), $this->lock(...))
            ->respond('POST', $this->path('unlock'), $this->unlock(...));
    }

    /**
     * Replaces the next answer to `lock` or `unlock`.
     */
    public function next(string $operation, mixed $answer): void
    {
        $this->api->respondOnce('POST', $this->path($operation), $answer);
    }

    /**
     * Carries out the next `lock` or `unlock`, but its answer does not arrive.
     */
    public function loseNextAnswer(string $operation): void
    {
        $this->next($operation, function (RecordedRequest $request) use ($operation): SidecarUnavailable {
            $operation === 'lock' ? $this->lock($request) : $this->unlock($request);

            return new SidecarUnavailable('The answer got lost');
        });
    }

    /** @return list<array<string, mixed>> the bodies of the `lock` or `unlock` requests */
    public function requests(string $operation): array
    {
        $requests = array_filter(
            $this->api->requests,
            fn(RecordedRequest $request): bool => $request->path === $this->path($operation),
        );

        return array_values(array_map(static fn(RecordedRequest $request): mixed => $request->json(), $requests));
    }

    /** @return array{success: bool} */
    public function lock(RecordedRequest $request): array
    {
        ['resourceId' => $resource, 'lockOwner' => $token] = $request->json();
        if (isset($this->owners[$resource])) {
            return ['success' => false];
        }
        $this->owners[$resource] = $token;

        return ['success' => true];
    }

    /** @return array{status: int} */
    private function unlock(RecordedRequest $request): array
    {
        ['resourceId' => $resource, 'lockOwner' => $token] = $request->json();
        if (($this->owners[$resource] ?? null) !== $token) {
            return ['status' => isset($this->owners[$resource]) ? 2 : 1];
        }
        unset($this->owners[$resource]);

        return ['status' => 0];
    }

    private function path(string $operation): string
    {
        return "/v1.0-alpha1/{$operation}/{$this->store}";
    }
}

class DaprLockStoreTest extends TestCase
{
    private LockSidecar $sidecar;

    protected function setUp(): void
    {
        $this->sidecar = new LockSidecar();
    }

    public function testIndependentKeysCannotReleaseOwnership(): void
    {
        foreach ([null, 'namespace'] as $namespace) {
            $store = new DaprLockStore($this->sidecar->handler, 'lockstore', $namespace);
            $key = new Key('resource');
            $store->save($key);
            $owners = $this->sidecar->owners;
            $store->putOffExpiration($key, 60);
            self::assertSame($owners, $this->sidecar->owners);
            foreach ([$store, new DaprLockStore($this->sidecar->handler, 'lockstore', $namespace)] as $competitor) {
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
                self::assertSame($owners, $this->sidecar->owners);
            }
            $store->delete($key);
            self::assertSame([], $this->sidecar->owners);
        }
    }

    public function testSaveAcquiresLock(): void
    {
        new DaprLockStore($this->sidecar->handler, 'lockstore', 'test-owner')->save(new Key('test-resource'));

        [$request] = $this->sidecar->requests('lock');
        self::assertSame('test-resource', $request['resourceId']);
        self::assertStringStartsWith('test-owner:', $request['lockOwner']);
        self::assertSame(300, $request['expiryInSeconds']);
    }

    public function testDeleteThrowsOnUnlockFailure(): void
    {
        $this->sidecar->next('unlock', ['status' => 3]);
        $store = new DaprLockStore($this->sidecar->handler);
        $key = new Key('test-resource');
        $store->save($key);

        $this->expectException(LockReleasingException::class);
        $this->expectExceptionMessage('status INTERNAL_ERROR');
        $store->delete($key);
    }

    public function testExistsReflectsLocalOwnership(): void
    {
        $store = new DaprLockStore($this->sidecar->handler);
        $key = new Key('test-resource');

        self::assertFalse($store->exists($key), 'Unacquired key should not report ownership');
        $store->save($key);
        self::assertTrue($store->exists($key));
        $store->delete($key);
        self::assertFalse($store->exists($key), 'Released key should not report ownership');
    }

    public function testALockWhoseAcquisitionGotNoAnswerCanBeReleased(): void
    {
        $this->sidecar->loseNextAnswer('lock');
        $lock = new LockFactory(new DaprLockStore($this->sidecar->handler))->createLock('resource');
        self::assertFailsToAcquire($lock);
        self::assertArrayHasKey('resource', $this->sidecar->owners, 'The sidecar has granted the lock');

        $lock->release();

        self::assertSame([], $this->sidecar->owners);
    }

    public function testALockWhoseAcquisitionGotNoAnswerCanBeAcquiredAgain(): void
    {
        $this->sidecar->loseNextAnswer('lock');
        $lock = new LockFactory(new DaprLockStore($this->sidecar->handler))->createLock('resource');
        self::assertFailsToAcquire($lock);

        self::assertTrue($lock->acquire());
        self::assertTrue($lock->isAcquired());
    }

    public function testAnAcquisitionThatWasNeverSentLeavesNothingToRelease(): void
    {
        $this->sidecar->next('lock', new ConnectionFailed('refused'));
        $lock = new LockFactory(new DaprLockStore($this->sidecar->handler))->createLock('resource');
        self::assertFailsToAcquire($lock);

        $lock->release();

        self::assertSame([], $this->sidecar->requests('unlock'));
    }

    public function testAKeyOfVersion1KeepsItsTokenWhenAnAcquisitionGetsNoAnswer(): void
    {
        $this->sidecar->owners = ['legacy' => 'legacy-owner'];
        $this->sidecar->loseNextAnswer('lock');
        $lock = new LockFactory(new DaprLockStore($this->sidecar->handler))
            ->createLockFromKey(self::legacyKey(), autoRelease: false);

        try {
            $lock->acquire();
            self::fail('The acquisition should fail');
        } catch (LockAcquiringException) {
            $lock->release();
        }

        self::assertSame([], $this->sidecar->owners);
        self::assertCount(1, $this->sidecar->requests('unlock'));
    }

    public function testAnExpiredLeaseCanBeReleasedAfterAConflict(): void
    {
        $store = new DaprLockStore($this->sidecar->handler, leaseSeconds: 1);
        $key = new Key('resource');
        $store->save($key);
        usleep(1_010_000);

        try {
            $store->save($key); // the first lease ends later in Dapr than by the clock of the app
            self::fail('Dapr still holds the first lease');
        } catch (LockConflictedException) {
            $store->delete($key);
        }

        self::assertSame([], $this->sidecar->owners);
    }

    private static function assertFailsToAcquire(LockInterface $lock): void
    {
        try {
            $lock->acquire();
            self::fail('The acquisition should fail');
        } catch (LockAcquiringException) {
            self::assertFalse($lock->isAcquired());
        }
    }

    private static function legacyKey(): Key
    {
        $key = new Key('legacy');
        $key->setState(DaprLockStore::class, 'legacy-owner');
        $key->setState(DaprLockStore::class . '.acquired', true);

        return $key;
    }

    private static function restored(Key $key): Key
    {
        $restored = unserialize(serialize($key));
        self::assertInstanceOf(Key::class, $restored);

        return $restored;
    }

    public function testLegacyKeyCanStillReleaseItsLease(): void
    {
        $this->sidecar->owners = ['legacy' => 'legacy-owner'];
        $store = new DaprLockStore($this->sidecar->handler);

        $key = self::restored(self::legacyKey());
        $store->delete($key);
        $store->delete($key);

        self::assertFalse($store->exists($key));
        self::assertSame([], $this->sidecar->owners);
        self::assertCount(1, $this->sidecar->requests('unlock'));
    }

    public function testUnacknowledgedReleaseCannotClaimTheSuccessorsLease(): void
    {
        $factory = new LockFactory(new DaprLockStore($this->sidecar->handler));
        $key = new Key('resource');
        $original = $factory->createLockFromKey($key, autoRelease: false);
        self::assertTrue($original->acquire());
        $originalToken = $this->sidecar->owners['resource'];
        $this->sidecar->loseNextAnswer('unlock');
        try {
            $original->release();
            self::fail('The unlock response was lost');
        } catch (LockReleasingException $exception) {
            self::assertInstanceOf(SidecarUnavailable::class, $exception->getPrevious());
        }

        $successor = $factory->createLock('resource', autoRelease: false);
        self::assertTrue($successor->acquire());
        $successorToken = $this->sidecar->owners['resource'];
        self::assertNotSame($originalToken, $successorToken);
        self::assertFalse($original->isAcquired());
        foreach ([$original->acquire(...), $original->refresh(...)] as $operation) {
            try {
                $operation();
                self::fail('An unconfirmed release must prevent local ownership claims');
            } catch (LockAcquiringException) {
            }
        }

        $factory->createLockFromKey(self::restored($key))->release();
        self::assertSame(
            [$originalToken, $originalToken],
            array_column($this->sidecar->requests('unlock'), 'lockOwner'),
        );
        self::assertSame(['resource' => $successorToken], $this->sidecar->owners);
        self::assertTrue($successor->isAcquired());
        self::assertCount(2, $this->sidecar->requests('lock'));
    }

    public function testSerializedKeyCanReleaseThroughAnEquivalentStore(): void
    {
        $key = new Key('resource');
        $factory = new LockFactory(new DaprLockStore($this->sidecar->handler));
        self::assertTrue($factory->createLockFromKey($key, autoRelease: false)->acquire());

        $factory = new LockFactory(new DaprLockStore($this->sidecar->handler));
        $lock = $factory->createLockFromKey(self::restored($key));
        self::assertTrue($lock->isAcquired());
        $lock->release();
        self::assertFalse($lock->isAcquired());
        self::assertSame([], $this->sidecar->owners);
    }

    public static function storeModes(): iterable
    {
        yield 'direct' => [false];
        yield 'combined' => [true];
    }

    #[DataProvider('storeModes')]
    public function testSymfonyLifecycle(bool $combined): void
    {
        $sidecars = $combined ? [$this->sidecar, new LockSidecar('second')] : [$this->sidecar];
        $store = new DaprLockStore($this->sidecar->handler);
        $factory = new LockFactory(
            $combined
                ? new CombinedStore(
                    [$store, new DaprLockStore($sidecars[1]->handler, 'second')],
                    new UnanimousStrategy(),
                )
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
        foreach ($sidecars as $sidecar) {
            self::assertSame([], $sidecar->owners);
        }

        self::assertTrue($lock->acquire());
        $lock->refresh(0.001);
        usleep(2_000);
        self::assertTrue($lock->isExpired());
        unset($lock);
        foreach ($sidecars as $sidecar) {
            self::assertSame([], $sidecar->owners);
            self::assertSame([300, 300], array_column($sidecar->requests('lock'), 'expiryInSeconds'));
            self::assertCount(2, $sidecar->requests('unlock'));
        }
    }

    #[DataProvider('storeModes')]
    public function testLateAcquisitionIsReleased(bool $combined): void
    {
        $this->sidecar->next('lock', function (RecordedRequest $request): array {
            usleep(1_020_000);

            return $this->sidecar->lock($request);
        });
        $store = new DaprLockStore($this->sidecar->handler, leaseSeconds: 1);
        $factory = new LockFactory($combined ? new CombinedStore([$store], new UnanimousStrategy()) : $store);

        self::assertFailsToAcquire($factory->createLock('late'));

        self::assertSame([1], array_column($this->sidecar->requests('lock'), 'expiryInSeconds'));
        self::assertSame([], $this->sidecar->owners);
    }

    public function testCombinedStoreKeepsSameNamedBackendsIndependentAcrossSerialization(): void
    {
        $sidecars = ['east' => new LockSidecar(), 'west' => new LockSidecar()];
        $factoryFor = static function (array $sidecars): LockFactory {
            $stores = [];
            foreach ($sidecars as $identity => $sidecar) {
                $stores[] = new DaprLockStore($sidecar->handler, storeIdentity: $identity);
            }
            return new LockFactory(new CombinedStore($stores, new UnanimousStrategy()));
        };

        $key = new Key('resource');
        self::assertTrue($factoryFor($sidecars)->createLockFromKey($key, autoRelease: false)->acquire());
        self::assertNotSame($sidecars['east']->owners['resource'], $sidecars['west']->owners['resource']);

        $factoryFor(array_reverse($sidecars, preserve_keys: true))
            ->createLockFromKey(self::restored($key))
            ->release();
        self::assertSame([], $sidecars['east']->owners);
        self::assertSame([], $sidecars['west']->owners);
    }

    public static function uncertainCombinedReleases(): iterable
    {
        yield 'original lease still held' => [false];
        yield 'successor acquired after remote expiry' => [true];
    }

    #[DataProvider('uncertainCombinedReleases')]
    public function testCombinedReleaseCanBeRetriedWithTheOriginalToken(bool $successorAcquired): void
    {
        $member = new DaprLockStore($this->sidecar->handler);
        $factory = new LockFactory(new CombinedStore([$member, new InMemoryStore()], new UnanimousStrategy()));
        $key = new Key('resource');
        $lock = $factory->createLockFromKey($key);
        self::assertTrue($lock->acquire());
        $originalToken = $this->sidecar->owners['resource'];

        // Symfony's CombinedStore logs and swallows the member exception.
        $this->sidecar->next('unlock', new ConnectionFailed('Unlock request did not reach Dapr'));
        $lock->release();
        self::assertSame(['resource' => $originalToken], $this->sidecar->owners);
        self::assertFalse($member->exists($key));
        self::assertFalse($lock->isAcquired());

        if ($successorAcquired) {
            $this->sidecar->owners['resource'] = 'successor';
        }
        $lock->release();
        self::assertSame($successorAcquired ? ['resource' => 'successor'] : [], $this->sidecar->owners);

        $lock->release();
        self::assertSame(
            [$originalToken, $originalToken],
            array_column($this->sidecar->requests('unlock'), 'lockOwner'),
        );
    }

    public function testCombinedStoreRollsBackOnlySuccessfulAcquisitions(): void
    {
        $free = new LockSidecar();
        $this->sidecar->owners = ['conflict' => 'someone else'];
        $factory = new LockFactory(new CombinedStore([
            new DaprLockStore($free->handler, storeIdentity: 'free'),
            new DaprLockStore($this->sidecar->handler, storeIdentity: 'taken'),
        ], new UnanimousStrategy()));

        self::assertFalse($factory->createLock('conflict')->acquire());

        self::assertCount(1, $free->requests('lock'));
        self::assertSame([], $free->owners);
        self::assertSame([], $this->sidecar->requests('unlock'));
    }
}
