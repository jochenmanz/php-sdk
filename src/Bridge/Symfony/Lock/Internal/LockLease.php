<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock\Internal;

use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Key;

/** @internal */
final readonly class LockLease
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
        private float $expiresAt,
        private LockLeasePhase $phase = LockLeasePhase::Acquired,
    ) {}

    public static function fromKey(Key $key, string $slot): ?self
    {
        if (!$key->hasState($slot)) {
            return null;
        }

        // @mago-expect analysis:mixed-assignment — Symfony Key state is untyped and checked below.
        $lease = $key->getState($slot);
        return $lease instanceof self ? $lease : null;
    }

    public static function forRelease(Key $key, string $slot): ?self
    {
        $lease = self::fromKey($key, $slot);

        return $lease === null ? null : new self($lease->token, $lease->expiresAt, LockLeasePhase::ReleaseUncertain);
    }

    public function remainingForAcquisition(): float
    {
        if ($this->phase === LockLeasePhase::ReleaseUncertain) {
            throw new LockAcquiringException('The Dapr lock release is unconfirmed. Retry release first.');
        }

        return $this->isUnanswered() ? 0.0 : $this->expiresAt - microtime(true);
    }

    /** Whether the sidecar may have granted the lock without the app having heard of it. */
    public function isUnanswered(): bool
    {
        return $this->phase === LockLeasePhase::AcquisitionUncertain;
    }

    public function isActive(): bool
    {
        return $this->phase === LockLeasePhase::Acquired && $this->expiresAt > microtime(true);
    }
}
