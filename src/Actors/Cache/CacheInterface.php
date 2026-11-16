<?php

declare(strict_types=1);

namespace Dapr\Actors\Cache;

use Dapr\Actors\ActorReference;

/**
 * Where an actor's state is cached between turns of one activation. `FileCache` (the default) and `MemoryCache` ship
 * with the SDK; set another implementation with `ActorConfig`'s `cacheClass` or the bridges' `actors_config.cache_class`.
 */
interface CacheInterface
{
    /**
     * CacheInterface constructor.
     *
     * @param ActorReference $reference
     * @param string $stateName The name of the state type
     */
    public function __construct(ActorReference $reference, string $stateName);

    /**
     * Retrieve a key from the cache
     *
     * @param string $key The key
     *
     * @return mixed The stored value
     */
    public function getKey(string $key): mixed;

    /**
     * Set a key's value in the cache
     *
     * @param string $key The key
     * @param mixed $data The cached value
     */
    public function setKey(string $key, mixed $data): void;

    /**
     * Evict a key from the cache
     *
     * @param string $key The key
     */
    public function evict(string $key): void;

    /**
     * Delete the entire cache
     */
    public function reset(): void;

    /**
     * Write to the cache
     */
    public function flushCache(): void;

    /**
     * Determine if a key is in the cache
     *
     * @param string $key The key to check
     *
     * @return bool True if the item is in the cache
     */
    public function hasKey(string $key): bool;

    /**
     * Clear all cached data for a given actor.
     */
    public function clearActor(string $daprType, string $actorId): void;
}
