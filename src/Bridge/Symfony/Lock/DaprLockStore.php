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
        $this->owner = $owner ?? 'dapr';
    }

    public function save(Key $key): void
    {
        $ttl = $key->getRemainingLifetime() ?? self::DEFAULT_TTL;
        if (!$key->hasState(__CLASS__)) {
            $key->setState(__CLASS__, $this->owner . ':' . bin2hex(random_bytes(32)));
        }
        $response = $this->lockHandler->tryLock(
            storeName: $this->storeName,
            resourceId: $key->__toString(),
            lockOwner: $this->token($key),
            expiryInSeconds: (int) ceil($ttl),
        );

        if (!$response) {
            throw new LockConflictedException('Failed to acquire Dapr lock for resource: ' . (string) $key);
        }

        $key->reduceLifetime($ttl);
        $key->setState(__CLASS__ . '.acquired', true);
    }

    public function waitAndSave(Key $key): void
    {
        throw new LockAcquiringException('Dapr lock store does not support blocking lock acquisition.');
    }

    public function delete(Key $key): void
    {
        if (!$key->hasState(__CLASS__ . '.acquired')) {
            throw new LockReleasingException('Cannot release a Dapr lock without acquisition.');
        }
        $response = $this->lockHandler->unlock(
            storeName: $this->storeName,
            resourceId: $key->__toString(),
            lockOwner: $this->token($key),
        );

        if ($response !== 'SUCCESS') {
            throw new LockReleasingException(
                'Failed to release Dapr lock for resource ' . (string) $key . ": status {$response}",
            );
        }
        $key->removeState(__CLASS__ . '.acquired');
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        if (!$key->hasState(__CLASS__ . '.acquired')) {
            throw new LockAcquiringException('Cannot refresh a Dapr lock without acquisition.');
        }
        $response = $this->lockHandler->tryLock(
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

    public function exists(Key $key): bool
    {
        throw new LockAcquiringException(
            'Dapr lock store does not support checking existence independently of acquisition.',
        );
    }

    private function token(Key $key): string
    {
        // @mago-expect analysis:mixed-assignment — Symfony Key state is untyped; validate the token below.
        $token = $key->getState(__CLASS__);
        if (!is_string($token)) {
            throw new LockAcquiringException('Invalid Dapr lock ownership state.');
        }
        return $token;
    }
}
