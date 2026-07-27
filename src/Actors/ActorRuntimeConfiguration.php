<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\Caches\FileCache;
use DateInterval;
use InvalidArgumentException;

/**
 * Typed configuration for actor runtime wiring.
 */
class ActorRuntimeConfiguration
{
    /**
     * @param array<class-string> $actors
     *
     * @throws InvalidArgumentException If validation fails
     */
    // @mago-expect lint:excessive-parameter-list — mirrors established ActorRuntimeConfig pattern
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
    ) {
        $this->validate();
    }

    private function validate(): void
    {
        foreach ($this->actors as $key => $class) {
            if (!is_string($class)) {
                throw new InvalidArgumentException(
                    'Actor class must be a string, got ' . get_debug_type($class) . " for key '{$key}'",
                );
            }
            if (!class_exists($class)) {
                throw new InvalidArgumentException("Actor class '{$class}' does not exist");
            }
        }

        if (!class_exists($this->cacheClass)) {
            throw new InvalidArgumentException("Cache class '{$this->cacheClass}' does not exist");
        }

        if ($this->remindersStoragePartitions !== null && $this->remindersStoragePartitions < 1) {
            throw new InvalidArgumentException(
                "Reminders storage partitions must be >= 1, got {$this->remindersStoragePartitions}",
            );
        }
    }
}
