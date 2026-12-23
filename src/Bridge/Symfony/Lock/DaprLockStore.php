<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock;

use Dapr\Bridge\Symfony\Lock\Internal\LockLease;
use Dapr\Bridge\Symfony\Lock\Internal\PendingAcquisitions;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\UnlockStatus;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

final class DaprLockStore implements PersistingStoreInterface
{
    private string $owner;
    private string $leaseSlot;

    public function __construct(
        private LockHandler $lockHandler,
        private string $storeName = 'lockstore',
        ?string $owner = null,
        private readonly int $leaseSeconds = 300,
        ?string $storeIdentity = null,
    ) {
        if ($leaseSeconds < 1 || $leaseSeconds > 2_147_483_647) {
            throw new \InvalidArgumentException('The Dapr lock lease must be a positive 32-bit integer in seconds.');
        }

        $this->owner = $owner ?? 'dapr';
        $this->leaseSlot = self::class . ':' . hash('sha256', serialize([$storeName, $this->owner, $storeIdentity]));
    }

    public function save(Key $key): void
    {
        $lease = LockLease::fromKey($key, $this->leaseSlot);
        if ($lease !== null && ($remaining = $lease->remainingForAcquisition()) > 0) {
            $key->reduceLifetime($remaining);
            return;
        }

        if (PendingAcquisitions::isPending($key, $this->leaseSlot)) {
            // Throw LockAcquiringException rather than LockConflictedException: Symfony's blocking acquire() retries
            // conflicts with usleep(), which would stall the scheduler and the pending acquisition.
            throw new LockAcquiringException(
                'Another acquisition of the Dapr lock for resource ' . (string) $key . ' is still pending.',
            );
        }

        $token = $this->owner . ':' . bin2hex(random_bytes(32));
        $expiresAt = microtime(true) + $this->leaseSeconds;
        PendingAcquisitions::begin($key, $this->leaseSlot);
        try {
            $response = $this->lockHandler->lock(
                storeName: $this->storeName,
                resourceId: (string) $key,
                lockOwner: $token,
                expiryInSeconds: $this->leaseSeconds,
            );
        } finally {
            PendingAcquisitions::end($key, $this->leaseSlot);
        }

        if (!$response) {
            throw new LockConflictedException('Failed to acquire Dapr lock for resource: ' . (string) $key);
        }

        LockLease::clearLegacyState($key);
        $key->setState($this->leaseSlot, new LockLease($token, $expiresAt));
        $key->reduceLifetime($expiresAt - microtime(true));
    }

    public function waitAndSave(Key $key): void
    {
        throw new LockAcquiringException('Dapr lock store does not support blocking lock acquisition.');
    }

    public function delete(Key $key): void
    {
        if (PendingAcquisitions::isPending($key, $this->leaseSlot)) {
            // Cannot release before acquisition completes; the pending call would acquire the lock afterward anyway.
            throw new LockReleasingException(
                'The Dapr lock for resource ' . (string) $key . ' is still being acquired, so it cannot be released.',
            );
        }

        $lease = LockLease::forRelease($key, $this->leaseSlot);
        if ($lease === null) {
            return;
        }
        $key->setState($this->leaseSlot, $lease);
        LockLease::clearLegacyState($key);

        $response = $this->lockHandler->unlock(
            storeName: $this->storeName,
            resourceId: (string) $key,
            lockOwner: $lease->token,
        );

        if ($response === UnlockStatus::InternalError) {
            throw new LockReleasingException(
                'Failed to release Dapr lock for resource ' . (string) $key . ": status {$response->value}",
            );
        }
        // Another task may have released and re-acquired while suspended; remove only the lease record we installed.
        if (LockLease::fromKey($key, $this->leaseSlot) === $lease) {
            $key->removeState($this->leaseSlot);
        }
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $lease = LockLease::fromKey($key, $this->leaseSlot);
        if ($lease === null) {
            if (LockLease::hasLegacyAcquisition($key)) {
                // A legacy key has no independent deadline that survives Symfony resetting its lifetime.
                $key->reduceLifetime(0);
                return;
            }
            throw new LockAcquiringException('Cannot refresh a Dapr lock without acquisition.');
        }

        $key->reduceLifetime(min($ttl, $lease->remainingForAcquisition()));
    }

    /**
     * Checks the local Dapr lease so Symfony can auto-release it even after a shorter Key TTL has elapsed.
     */
    public function exists(Key $key): bool
    {
        $lease = LockLease::fromKey($key, $this->leaseSlot);
        if ($lease !== null) {
            return $lease->isActive();
        }

        return LockLease::hasLegacyAcquisition($key) && !$key->isExpired();
    }
}
