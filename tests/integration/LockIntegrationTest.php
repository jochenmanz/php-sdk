<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Client\UnlockStatus;
use PHPUnit\Framework\TestCase;

class LockIntegrationTest extends TestCase
{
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
