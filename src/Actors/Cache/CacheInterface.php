<?php

declare(strict_types=1);

namespace Dapr\Actors\Cache;

use Dapr\Actors\ActorReference;

interface CacheInterface
{
    /**
     * @param ActorReference $reference
     * @param string $stateName The name of the state type
     */
    public function __construct(ActorReference $reference, string $stateName);

    /**
     * @param string $key The key
     *
     * @return mixed The stored value
     */
    public function getKey(string $key): mixed;

    /**
     * @param string $key The key
     * @param mixed $data The cached value
     */
    public function setKey(string $key, mixed $data): void;

    /**
     * @param string $key The key
     */
    public function evict(string $key): void;

    public function reset(): void;

    public function flushCache(): void;

    /**
     * @param string $key The key to check
     *
     * @return bool True if the item is in the cache
     */
    public function hasKey(string $key): bool;

    public function clearActor(string $daprType, string $actorId): void;
}
