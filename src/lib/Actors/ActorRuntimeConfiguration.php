<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\FileCache;
use DateInterval;

/**
 * Typed configuration for actor runtime wiring.
 */
class ActorRuntimeConfiguration
{
    /**
     * @param array<class-string> $actors
     */
    public function __construct(
        public readonly array $actors = [],
        public readonly DateInterval|null $idleTimeout = null,
        public readonly DateInterval|null $scanInterval = null,
        public readonly DateInterval|null $drainTimeout = null,
        public readonly bool|null $drainEnabled = null,
        public readonly ReentrantConfig|null $reentrantConfig = null,
        public readonly int|null $remindersStoragePartitions = null,
        /** @var class-string */
        public readonly string $cacheClass = FileCache::class,
    ) {}
}
