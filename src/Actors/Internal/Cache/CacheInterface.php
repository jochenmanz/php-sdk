<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal\Cache;

use Dapr\Actors\ActorReference;

/**
 * @internal
 */
interface CacheInterface
{
    public function __construct(ActorReference $reference, string $stateName);

    public function getKey(string $key): mixed;

    public function setKey(string $key, mixed $data): void;

    public function evict(string $key): void;

    public function reset(): void;

    public function flushCache(): void;

    public function hasKey(string $key): bool;

    public function clearActor(string $daprType, string $actorId): void;
}
