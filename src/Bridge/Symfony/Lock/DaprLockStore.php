<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock;

use Dapr\Client\Handlers\LockHandler;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

class DaprLockStore implements PersistingStoreInterface
{
    private const int DEFAULT_TTL = 30;

    // The key's state bag is the only place the lifecycle lives, so serialized keys of older versions stay valid.
    private const string TOKEN = self::class;
    private const string ACQUIRED = self::class . '.acquired';

    private string $owner;

    public function __construct(
        private LockHandler $lockHandler,
        private string $storeName = 'lockstore',
        ?string $owner = null,
    ) {
        $this->owner = $owner ?? 'dapr';
    }

    public function save(Key $key): void
    {
        $ttl = $key->getRemainingLifetime() ?? self::DEFAULT_TTL;
        if (self::phase($key) === LockKeyPhase::Fresh) {
            $key->setState(self::TOKEN, $this->owner . ':' . bin2hex(random_bytes(32)));
        }
        $response = $this->lockHandler->lock(
            storeName: $this->storeName,
            resourceId: $key->__toString(),
            lockOwner: $this->token($key),
            expiryInSeconds: (int) ceil($ttl),
        );

        if (!$response) {
            throw new LockConflictedException('Failed to acquire Dapr lock for resource: ' . (string) $key);
        }

        $key->reduceLifetime($ttl);
        $key->setState(self::ACQUIRED, true);
    }

    public function waitAndSave(Key $key): void
    {
        throw new LockAcquiringException('Dapr lock store does not support blocking lock acquisition.');
    }

    public function delete(Key $key): void
    {
        if (self::phase($key) !== LockKeyPhase::Acquired) {
            throw new LockReleasingException('Cannot release a Dapr lock without acquisition.');
        }
        $response = $this->lockHandler->unlock(
            storeName: $this->storeName,
            resourceId: $key->__toString(),
            lockOwner: $this->token($key),
        );

        if ($response !== \Dapr\Client\UnlockStatus::Success) {
            throw new LockReleasingException(
                'Failed to release Dapr lock for resource ' . (string) $key . ": status {$response->value}",
            );
        }
        $key->removeState(self::ACQUIRED);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        if (self::phase($key) !== LockKeyPhase::Acquired) {
            throw new LockAcquiringException('Cannot refresh a Dapr lock without acquisition.');
        }
        $response = $this->lockHandler->lock(
            storeName: $this->storeName,
            resourceId: $key->__toString(),
            lockOwner: $this->token($key),
            expiryInSeconds: (int) ceil($ttl),
        );

        if (!$response) {
            throw new LockAcquiringException('Failed to refresh Dapr lock for resource: ' . (string) $key);
        }

        $key->reduceLifetime($ttl);
    }

    /**
     * Whether this key holds the lock as far as the store can tell. Dapr has no lock query, so this is local ownership:
     * a lock that expired and was taken by someone else is only noticed through the key's own lifetime.
     */
    public function exists(Key $key): bool
    {
        return self::phase($key) === LockKeyPhase::Acquired && !$key->isExpired();
    }

    private static function phase(Key $key): LockKeyPhase
    {
        return match (true) {
            !$key->hasState(self::TOKEN) => LockKeyPhase::Fresh,
            $key->hasState(self::ACQUIRED) => LockKeyPhase::Acquired,
            default => LockKeyPhase::Tokened,
        };
    }

    private function token(Key $key): string
    {
        // @mago-expect analysis:mixed-assignment — Symfony Key state is untyped; validate the token below.
        $token = $key->getState(self::TOKEN);
        if (!is_string($token)) {
            throw new LockAcquiringException('Invalid Dapr lock ownership state.');
        }
        return $token;
    }
}
