<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\Cache\FileCache;
use Fiber;
use RuntimeException;

final class HostedFaultyFileCache extends FileCache
{
    public static bool $failNextClear = false;
    public static bool $suspendNextReset = false;

    public static int $clearAttempts = 0;

    #[\Override]
    public function clearActor(string $daprType, string $actorId): void
    {
        ++self::$clearAttempts;
        if (self::$failNextClear) {
            self::$failNextClear = false;
            throw new RuntimeException('the cache store is unavailable');
        }
        parent::clearActor($daprType, $actorId);
    }

    #[\Override]
    public function reset(): void
    {
        if (self::$suspendNextReset && Fiber::getCurrent() !== null) {
            self::$suspendNextReset = false;
            Fiber::suspend();
        }
        parent::reset();
    }
}
