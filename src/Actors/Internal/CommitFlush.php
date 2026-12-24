<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Internal\Cache\CacheInterface;
use Dapr\Exceptions\TaskCancelled;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @internal
 */
final class CommitFlush
{
    private function __construct() {}

    /**
     * Flushes the actor cache after commit. On failure, clears the cache in memory and storage so stale state cannot
     * be served; invalidation errors are logged rather than thrown because the sidecar already committed the state.
     * Any {@see TaskCancelled} is rethrown after invalidation completes.
     *
     * @return bool whether the flush succeeded without error
     */
    public static function run(CacheInterface $cache, LoggerInterface $logger): bool
    {
        // Defer cancellation until invalidation finishes so the cache cannot serve stale state.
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
