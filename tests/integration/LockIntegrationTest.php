<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Client\DaprClient;
use Dapr\Client\UnlockStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockExpiredException;
use Symfony\Component\Lock\LockFactory;

class LockIntegrationTest extends TestCase
{
    public function testSymfonyLockLifecycle(): void
    {
        $handler = DaprClient::create(timeout: 2.0)->lock;
        $resource = 'symfony-' . bin2hex(random_bytes(8));
        $lock = new LockFactory(new DaprLockStore($handler))->createLock($resource);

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

    public function testSymfonyRefreshAfterLeaseExpiryPreservesTheNextOwner(): void
    {
        $handler = DaprClient::create(timeout: 2.0)->lock;
        $resource = 'symfony-expiry-' . bin2hex(random_bytes(8));
        $lock = new LockFactory(new DaprLockStore($handler, leaseSeconds: 1))->createLock($resource);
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
