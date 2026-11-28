<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock;

use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\UnlockStatus;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

class DaprLockStore implements PersistingStoreInterface
{
    private const string LEGACY_TOKEN = self::class;
    private const string LEGACY_ACQUIRED = self::class . '.acquired';

    private string $owner;
    private string $leaseSlot;

    public function __construct(
        private LockHandler $lockHandler,
        private string $storeName = 'lockstore',
        ?string $owner = null,
        private readonly int $leaseSeconds = 300,
    ) {
        if ($leaseSeconds < 1 || $leaseSeconds > 2_147_483_647) {
            throw new \InvalidArgumentException('The Dapr lock lease must be a positive 32-bit integer in seconds.');
        }

        $this->owner = $owner ?? 'dapr';
        $this->leaseSlot = self::class . ':' . bin2hex(random_bytes(16));
    }

    public function save(Key $key): void
    {
        $lease = LockLease::fromKey($key, $this->leaseSlot);
        if ($lease !== null && $lease->expiresAt > microtime(true)) {
            $key->reduceLifetime($lease->expiresAt - microtime(true));
            return;
        }

        $token = $this->owner . ':' . bin2hex(random_bytes(32));
        $expiresAt = microtime(true) + $this->leaseSeconds;
        $response = $this->lockHandler->lock(
            storeName: $this->storeName,
            resourceId: (string) $key,
            lockOwner: $token,
            expiryInSeconds: $this->leaseSeconds,
        );

        if (!$response) {
            throw new LockConflictedException('Failed to acquire Dapr lock for resource: ' . (string) $key);
        }

        $key->removeState(self::LEGACY_ACQUIRED);
        $key->removeState(self::LEGACY_TOKEN);
        $key->setState($this->leaseSlot, new LockLease($token, $expiresAt));
        $key->reduceLifetime($expiresAt - microtime(true));
    }

    public function waitAndSave(Key $key): void
    {
        throw new LockAcquiringException('Dapr lock store does not support blocking lock acquisition.');
    }

    public function delete(Key $key): void
    {
        $token = LockLease::fromKey($key, $this->leaseSlot)?->token;
        if ($token === null && $key->hasState(self::LEGACY_ACQUIRED)) {
            // Keys serialized by the previous store still carry their original unlock token.
            // @mago-expect analysis:mixed-assignment — Symfony Key state is untyped and checked below.
            $legacyToken = $key->getState(self::LEGACY_TOKEN);
            if (is_string($legacyToken)) {
                $token = $legacyToken;
            }
        }
        if ($token === null) {
            return;
        }

        $response = $this->lockHandler->unlock(
            storeName: $this->storeName,
            resourceId: (string) $key,
            lockOwner: $token,
        );

        if ($response === UnlockStatus::InternalError) {
            throw new LockReleasingException(
                'Failed to release Dapr lock for resource ' . (string) $key . ": status {$response->value}",
            );
        }
        $key->removeState($this->leaseSlot);
        $key->removeState(self::LEGACY_ACQUIRED);
        $key->removeState(self::LEGACY_TOKEN);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $lease = LockLease::fromKey($key, $this->leaseSlot);
        if ($lease === null) {
            if ($key->hasState(self::LEGACY_ACQUIRED)) {
                // A legacy key has no independent deadline that survives Symfony resetting its lifetime.
                $key->reduceLifetime(0);
                return;
            }
            throw new LockAcquiringException('Cannot refresh a Dapr lock without acquisition.');
        }

        $key->reduceLifetime(min($ttl, $lease->expiresAt - microtime(true)));
    }

    /**
     * Checks the local Dapr lease so Symfony can auto-release it even after a shorter Key TTL has elapsed.
     */
    public function exists(Key $key): bool
    {
        $lease = LockLease::fromKey($key, $this->leaseSlot);
        if ($lease !== null) {
            return $lease->expiresAt > microtime(true);
        }

        return $key->hasState(self::LEGACY_ACQUIRED) && !$key->isExpired();
    }
}
