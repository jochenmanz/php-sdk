<?php

declare(strict_types=1);

namespace Dapr\Actors\Cache;

use Dapr\Actors\ActorReference;

/**
 * Class MemoryCache
 * @package Dapr\Actors\Cache
 */
class MemoryCache implements CacheInterface
{
    protected array $data = [];

    /**
     * @inheritDoc
     */
    public function __construct(ActorReference $reference, string $stateName) {}

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getKey(string $key): mixed
    {
        if ($this->hasKey($key)) {
            return $this->data[$key];
        }
        throw new \Dapr\Exceptions\KeyNotFound();
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function setKey(string $key, mixed $data): void
    {
        $this->data[$key] = $data;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function evict(string $key): void
    {
        unset($this->data[$key]);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function reset(): void
    {
        $this->data = [];
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function flushCache(): void {}

    #[\Override]
    public function hasKey(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    #[\Override]
    public function clearActor(string $daprType, string $actorId): void {}
}
