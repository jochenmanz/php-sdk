<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\HostedActors;

use Dapr\Actors\Cache\FileCache;
use Fiber;

final class HostedSuspendingFileCache extends FileCache
{
    public static int $clears = 0;

    #[\Override]
    public function clearActor(string $daprType, string $actorId): void
    {
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend();
        }
        parent::clearActor($daprType, $actorId);
        ++self::$clears;
    }
}
