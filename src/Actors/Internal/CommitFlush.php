<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Cache\CacheInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What happens to an actor state's cache once the sidecar has acknowledged a commit.
 *
 * @internal
 */
final class CommitFlush
{
    private function __construct() {}

    /**
     * Flushes the cache. A cache that missed the committed values would serve stale state, so when the flush fails the
     * cache is emptied in memory and in storage; a failure of that is logged too, never thrown, because the sidecar
     * holds the operations and they must not be sent again.
     *
     * @return bool whether the flush went through without error
     */
    public static function run(CacheInterface $cache, LoggerInterface $logger): bool
    {
        try {
            $cache->flushCache();

            return true;
        } catch (Throwable $flushError) {
            $logger->error('Actor state cache flush failed after commit', ['exception' => $flushError]);
        }

        try {
            $cache->reset();
            $cache->flushCache();
        } catch (Throwable $invalidateError) {
            $logger->error('Actor state cache invalidation failed', ['exception' => $invalidateError]);
        }

        return false;
    }
}
