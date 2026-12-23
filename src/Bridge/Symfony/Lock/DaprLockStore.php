<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock;

use Dapr\Bridge\Symfony\Lock\Internal\LockLease;
use Dapr\Bridge\Symfony\Lock\Internal\LockLeasePhase;
use Dapr\Bridge\Symfony\Lock\Internal\PendingAcquisitions;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\UnlockStatus;
use Dapr\Exceptions\ConnectionFailed;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

// @mago-expect lint:cyclomatic-complexity — one small branch per state of the lease in each operation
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
            if ($lease?->isUnanswered()) {
                $this->giveBack($key, $lease);
                $lease = null;
            }
            $isGranted = $this->lock(
                $key,
                new LockLease($token, $expiresAt, LockLeasePhase::AcquisitionUncertain),
                previous: $lease,
            );
        } finally {
            PendingAcquisitions::end($key, $this->leaseSlot);
        }

        if (!$isGranted) {
            throw new LockConflictedException('Failed to acquire Dapr lock for resource: ' . (string) $key);
        }

        LockLease::clearLegacyState($key);
        $key->setState($this->leaseSlot, new LockLease($token, $expiresAt));
        $key->reduceLifetime($expiresAt - microtime(true));
    }

    /**
     * Asks for the lock. Until the sidecar has answered, the key holds `$lease`, so that a lock that it has granted can be
     * released even if the answer never arrives. A key of 1.x keeps its own token, which may hold the lock.
     *
     * @param ?LockLease $previous a lease that has expired by the clock of the app, but maybe not yet in Dapr
     */
    private function lock(Key $key, LockLease $lease, ?LockLease $previous): bool
    {
        if (!LockLease::hasLegacyAcquisition($key)) {
            $key->setState($this->leaseSlot, $lease);
        }
        try {
            $isGranted = $this->lockHandler->lock(
                storeName: $this->storeName,
                resourceId: (string) $key,
                lockOwner: $lease->token,
                expiryInSeconds: $this->leaseSeconds,
            );
        } catch (ConnectionFailed $notSent) {
            $this->restore($key, $previous);
            throw $notSent;
        }
        if (!$isGranted) {
            $this->restore($key, $previous);
        }

        return $isGranted;
    }

    private function restore(Key $key, ?LockLease $lease): void
    {
        $lease === null ? $key->removeState($this->leaseSlot) : $key->setState($this->leaseSlot, $lease);
    }

    /**
     * Releases a lock that the sidecar may have granted without the app having heard of it.
     */
    private function giveBack(Key $key, LockLease $lease): void
    {
        try {
            $this->unlock($key, $lease);
        } catch (LockReleasingException $failure) {
            throw new LockAcquiringException($failure->getMessage(), previous: $failure);
        }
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

        $this->unlock($key, $lease);
        // Another task may have released and re-acquired while suspended; remove only the lease record we installed.
        if (LockLease::fromKey($key, $this->leaseSlot) === $lease) {
            $key->removeState($this->leaseSlot);
        }
    }

    /**
     * @throws LockReleasingException when the store did not release the lock; it does not matter who holds it otherwise
     */
    private function unlock(Key $key, LockLease $lease): void
    {
        $status = $this->lockHandler->unlock(
            storeName: $this->storeName,
            resourceId: (string) $key,
            lockOwner: $lease->token,
        );
        if ($status === UnlockStatus::InternalError) {
            throw new LockReleasingException(
                'Failed to release Dapr lock for resource ' . (string) $key . ": status {$status->value}",
            );
        }
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $lease = LockLease::fromKey($key, $this->leaseSlot);
        if ($lease === null || $lease->isUnanswered()) {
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
