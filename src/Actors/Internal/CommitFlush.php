<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Cache\CacheInterface;
use Dapr\Exceptions\TaskCancelled;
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
     * holds the operations and they must not be sent again. A cancellation is rethrown after the invalidation.
     *
     * @return bool whether the flush went through without error
     */
    public static function run(CacheInterface $cache, LoggerInterface $logger): bool
    {
        // A cancellation does not skip the invalidation: it is rethrown once the cache cannot serve stale state
        $cancelled = null;
        try {
            $cache->flushCache();

            return true;
        } catch (Throwable $flushError) {
            $cancelled = $flushError instanceof TaskCancelled ? $flushError : null;
            $logger->error('Actor state cache flush failed after commit', ['exception' => $flushError]);
        }

        try {
            $cache->reset();
            $cache->flushCache();
        } catch (Throwable $invalidateError) {
            $cancelled ??= $invalidateError instanceof TaskCancelled ? $invalidateError : null;
            $logger->error('Actor state cache invalidation failed', ['exception' => $invalidateError]);
        }
        if ($cancelled !== null) {
            throw $cancelled;
        }

        return false;
    }
}
