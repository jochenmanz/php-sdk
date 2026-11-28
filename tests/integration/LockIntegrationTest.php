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
        self::assertTrue($lock->lock('lockstore', $resource, 'owner-a', 3));

        try {
            self::assertFalse($lock->lock('lockstore', $resource, 'owner-a', 60));
            self::assertFalse($lock->lock('lockstore', $resource, 'owner-b', 30));

            // Allow for CI scheduling delays while keeping the deadline well below the requested extension.
            $deadline = hrtime(true) + 10_000_000_000;
            do {
                usleep(100_000);
                if ($lock->lock('lockstore', $resource, 'owner-b', 30)) {
                    self::assertSame(UnlockStatus::Success, $lock->unlock('lockstore', $resource, 'owner-b'));
                    return;
                }
            } while (hrtime(true) < $deadline);

            self::fail('The second owner could not acquire the lock after the original lease expired');
        } finally {
            $lock->unlock('lockstore', $resource, 'owner-a');
        }
    }
}
