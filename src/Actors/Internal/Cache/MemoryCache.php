<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal\Cache;

use Dapr\Actors\ActorReference;

/**
 * @internal
 */
class MemoryCache implements CacheInterface
{
    protected array $data = [];

    public function __construct(ActorReference $reference, string $stateName) {}

    #[\Override]
    public function getKey(string $key): mixed
    {
        if ($this->hasKey($key)) {
            return $this->data[$key];
        }
        throw new \Dapr\Exceptions\Internal\KeyNotFound();
    }

    #[\Override]
    public function setKey(string $key, mixed $data): void
    {
        $this->data[$key] = $data;
    }

    #[\Override]
    public function evict(string $key): void
    {
        unset($this->data[$key]);
    }

    #[\Override]
    public function reset(): void
    {
        $this->data = [];
    }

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
