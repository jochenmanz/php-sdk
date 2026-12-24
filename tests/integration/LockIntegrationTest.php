<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Client\UnlockStatus;
use GuzzleHttp\Promise\PromiseInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockExpiredException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\CombinedStore;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Strategy\UnanimousStrategy;

class LockIntegrationTest extends TestCase
{
    public static function symfonyStoreModes(): iterable
    {
        yield 'direct' => [false];
        yield 'combined' => [true];
    }

    #[DataProvider('symfonyStoreModes')]
    public function testSymfonyLockLifecycle(bool $combined): void
    {
        $handler = DaprClient::create(timeout: 2.0)->lock;
        $store = new DaprLockStore($handler);
        $factory = new LockFactory(
            $combined ? new CombinedStore([$store, new InMemoryStore()], new UnanimousStrategy()) : $store,
        );
        $resource = 'symfony-' . bin2hex(random_bytes(8));
        $lock = $factory->createLock($resource);

        $lock->release();
        self::assertTrue($lock->acquire());
        $lock->refresh(600);
        self::assertGreaterThan(0, $lock->getRemainingLifetime());
        self::assertLessThan(300, $lock->getRemainingLifetime());
        self::assertFalse($handler->lock('lockstore', $resource, 'probe', 30));
        $lock->release();
        self::assertTrue($handler->lock('lockstore', $resource, 'probe', 30));
        self::assertSame(UnlockStatus::Success, $handler->unlock('lockstore', $resource, 'probe'));

        self::assertTrue($lock->acquire());
        unset($lock);
        self::assertTrue($handler->lock('lockstore', $resource, 'probe', 30));
        self::assertSame(UnlockStatus::Success, $handler->unlock('lockstore', $resource, 'probe'));
    }

    #[DataProvider('symfonyStoreModes')]
    public function testSymfonyRefreshAfterLeaseExpiryPreservesTheNextOwner(bool $combined): void
    {
        $handler = DaprClient::create(timeout: 2.0)->lock;
        $store = new DaprLockStore($handler, leaseSeconds: 1);
        $factory = new LockFactory(
            $combined ? new CombinedStore([$store, new InMemoryStore()], new UnanimousStrategy()) : $store,
        );
        $resource = 'symfony-expiry-' . bin2hex(random_bytes(8));
        $lock = $factory->createLock($resource);
        self::assertTrue($lock->acquire());
        self::assertLessThan(1, $lock->getRemainingLifetime());

        $deadline = microtime(true) + 3;
        do {
            $acquired = $handler->lock('lockstore', $resource, 'successor', 30);
            if ($acquired) {
                break;
            }
            usleep(25_000);
        } while (microtime(true) < $deadline);
        self::assertTrue($acquired, 'The fixed lease should expire on the sidecar');

        try {
            try {
                $lock->refresh();
                self::fail('Refresh succeeded after the fixed lease expired');
            } catch (LockAcquiringException $exception) {
                self::assertInstanceOf(LockExpiredException::class, $exception->getPrevious());
            }
            $lock->release();
            self::assertFalse($handler->lock('lockstore', $resource, 'probe', 30));
        } finally {
            self::assertSame(UnlockStatus::Success, $handler->unlock('lockstore', $resource, 'successor'));
        }
    }

    #[DataProvider('symfonyStoreModes')]
    public function testSymfonyRejectsASidecarReplyAfterTheLocalDeadline(bool $combined): void
    {
        $handler = DaprClient::create(timeout: 2.0)->lock;
        $delayed = new class implements SidecarTransport {
            #[\Override]
            public function request(string $method, string $path, array $options = []): PromiseInterface
            {
                $answer = new CurlTransport(SidecarConfig::fromEnvironment(), timeout: 2.0)->request($method, $path, $options);
                if (str_contains($path, '/lock/')) {
                    $answer->wait();
                    usleep(1_020_000);
                }

                return $answer;
            }
        };
        $store = new DaprLockStore(new LockHandler($delayed), leaseSeconds: 1);
        $factory = new LockFactory(
            $combined ? new CombinedStore([$store, new InMemoryStore()], new UnanimousStrategy()) : $store,
        );
        $resource = 'symfony-late-' . bin2hex(random_bytes(8));

        try {
            $factory->createLock($resource)->acquire();
            self::fail('Acquisition succeeded after the local deadline');
        } catch (LockAcquiringException $exception) {
            $cause = $exception->getPrevious();
            if ($cause instanceof LockAcquiringException) {
                $cause = $cause->getPrevious();
            }
            self::assertInstanceOf(LockExpiredException::class, $cause);
        }

        self::assertTrue($handler->lock('lockstore', $resource, 'probe', 30));
        self::assertSame(UnlockStatus::Success, $handler->unlock('lockstore', $resource, 'probe'));
    }

    public function testSerializedSymfonyKeyReleasesThroughANewSidecarClient(): void
    {
        $key = new Key('symfony-transfer-' . bin2hex(random_bytes(8)));
        $factory = new LockFactory(new DaprLockStore(DaprClient::create(timeout: 2.0)->lock));
        $lock = $factory->createLockFromKey($key, autoRelease: false);
        self::assertTrue($lock->acquire());

        $restored = unserialize(serialize($key));
        self::assertInstanceOf(Key::class, $restored);

        $handler = DaprClient::create(timeout: 2.0)->lock;
        $factory = new LockFactory(new DaprLockStore($handler));
        $factory->createLockFromKey($restored)->release();
        self::assertTrue($handler->lock('lockstore', (string) $key, 'probe', 30));
        self::assertSame(UnlockStatus::Success, $handler->unlock('lockstore', (string) $key, 'probe'));
    }

    public function testOnlyTheCurrentOwnerCanUnlock(): void
    {
        $lock = DaprClient::create()->lock;
        $resource = 'ownership-' . bin2hex(random_bytes(8));
        self::assertTrue($lock->lock('lockstore', $resource, 'owner-a', 30));

        try {
            self::assertFalse($lock->lock('lockstore', $resource, 'owner-b', 30));
            self::assertSame(UnlockStatus::LockBelongsToOthers, $lock->unlock('lockstore', $resource, 'owner-b'));
            self::assertFalse($lock->lock('lockstore', $resource, 'owner-b', 30));
        } finally {
            self::assertSame(UnlockStatus::Success, $lock->unlock('lockstore', $resource, 'owner-a'));
        }

        self::assertTrue($lock->lock('lockstore', $resource, 'owner-b', 30));
        self::assertSame(UnlockStatus::Success, $lock->unlock('lockstore', $resource, 'owner-b'));
    }

    public function testSameOwnerCannotReacquireOrExtendTheLease(): void
    {
        $lock = DaprClient::create(timeout: 2.0)->lock;
        $resource = 'lease-' . bin2hex(random_bytes(8));
        $started = hrtime(true);
        self::assertTrue($lock->lock('lockstore', $resource, 'owner-a', 3));
        $acquired = hrtime(true);

        try {
            self::assertFalse($lock->lock('lockstore', $resource, 'owner-a', 60));

            // Redis grants the lease between the two timestamps. Probe 500 ms before the earliest
            // possible expiry and allow 1 s after the latest possible expiry for polling and CI delays.
            $lowerBound = $started + 2_500_000_000;
            $deadline = $acquired + 4_000_000_000;
            while (hrtime(true) < $lowerBound) {
                usleep(50_000);
            }

            $blocked = !$lock->lock('lockstore', $resource, 'owner-b', 30);
            if (!$blocked) {
                $lock->unlock('lockstore', $resource, 'owner-b');
            }
            self::assertTrue($blocked, 'The second owner acquired the lock at the early probe');

            while (hrtime(true) < $deadline) {
                if ($lock->lock('lockstore', $resource, 'owner-b', 30)) {
                    $completed = hrtime(true);
                    self::assertSame(UnlockStatus::Success, $lock->unlock('lockstore', $resource, 'owner-b'));
                    self::assertLessThanOrEqual($deadline, $completed, 'The successful acquisition finished late');
                    return;
                }
                usleep(50_000);
            }

            self::fail('The second owner could not acquire the lock after the original lease expired');
        } finally {
            $lock->unlock('lockstore', $resource, 'owner-a');
        }
    }
}
