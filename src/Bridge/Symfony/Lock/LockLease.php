<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Lock;

use Symfony\Component\Lock\Key;

/** @internal */
final readonly class LockLease
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
        public float $expiresAt,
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
}
