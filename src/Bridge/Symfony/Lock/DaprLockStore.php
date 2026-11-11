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

    private string $owner;

    public function __construct(
        private LockHandler $lockHandler,
        private string $storeName = 'lockstore',
        ?string $owner = null,
    ) {
        $this->owner = $owner ?? 'dapr-' . hash('xxh64', $_SERVER['HOSTNAME'] ?? php_uname('n'), false);
    }

    public function save(Key $key): void
    {
        $ttl = $key->getRemainingLifetime() ?? self::DEFAULT_TTL;
        $response = $this->lockHandler->tryLock(
            storeName: $this->storeName,
            resourceId: $key->__toString(),
            lockOwner: $this->owner,
            expiryInSeconds: (int) ceil($ttl),
        );

        if (!$response) {
            throw new LockConflictedException('Failed to acquire Dapr lock for resource: ' . (string) $key);
        }

        $key->reduceLifetime($ttl);
    }

    public function waitAndSave(Key $key): void
    {
        throw new LockAcquiringException('Dapr lock store does not support blocking lock acquisition.');
    }

    public function delete(Key $key): void
    {
        $response = $this->lockHandler->unlock(
            storeName: $this->storeName,
            resourceId: $key->__toString(),
            lockOwner: $this->owner,
        );

        if ($response !== 'SUCCESS') {
            throw new LockReleasingException("Failed to release Dapr lock for resource " . (string) $key . ": status {$response}");
        }
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $response = $this->lockHandler->tryLock(
            storeName: $this->storeName,
            resourceId: $key->__toString(),
            lockOwner: $this->owner,
            expiryInSeconds: (int) ceil($ttl),
        );

        if (!$response) {
            throw new LockAcquiringException('Failed to refresh Dapr lock for resource: ' . (string) $key);
        }

        $key->reduceLifetime($ttl);
    }

    public function exists(Key $key): bool
    {
        throw new LockAcquiringException(
            'Dapr lock store does not support checking existence independently of acquisition.',
        );
    }
}
