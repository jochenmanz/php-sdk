<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal\Caches;

use Dapr\Actors\ActorReference;

/**
 * Interface CacheInterface
 * @package Dapr\Actors\Internal\Caches
 */
interface CacheInterface
{
    /**
     * CacheInterface constructor.
     *
     * @param ActorReference $reference
     * @param string $state_name The name of the state type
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
