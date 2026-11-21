<?php

declare(strict_types=1);

namespace Dapr\Mocks\ActorSchedule;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Cache\CacheInterface;
use Dapr\Exceptions\KeyNotFound;
use Throwable;

/**
 * In-memory {@see CacheInterface} seam double backed by {@see ActorWorld} with per-operation
 * suspension seams and generation-tracked persistence (mirroring FileCache without disk I/O).
 */
final class SeamCache implements CacheInterface
{
    /** @var array<string, mixed> */
    private array $data = [];

    /** @var array<string, array{writerTurnId: ?int, writerFiber: ?string}> */
    private array $entryWriters = [];

    private readonly string $actorKey;

    public function __construct(
        private readonly ActorReference $reference,
        private readonly string $stateName,
        private readonly ?ActorWorld $world = null,
        private readonly ?Seams $seams = null,
        private readonly int $generation = 0,
    ) {
        $this->actorKey = ActorWorld::keyOf($this->reference);
        $this->seams?->point(Seams::CACHE_CONSTRUCT, [
            'key' => $this->actorKey,
            'stateName' => $this->stateName,
            'generation' => $this->generation,
        ]);

        if ($this->world !== null && $this->stateName !== '') {
            $this->data = $this->world->readPersistedCache($this->actorKey, $this->stateName);
        }
    }

    #[\Override]
    public function getKey(string $key): mixed
    {
        $this->seams?->point(Seams::CACHE_GET, [
            'key' => $this->actorKey,
            'stateName' => $this->stateName,
            'property' => $key,
            'generation' => $this->generation,
        ]);

        if (!$this->hasKey($key)) {
            throw new KeyNotFound();
        }

        return $this->data[$key];
    }

    #[\Override]
    public function setKey(string $key, mixed $data): void
    {
        $this->seams?->point(Seams::CACHE_SET, [
            'key' => $this->actorKey,
            'stateName' => $this->stateName,
            'property' => $key,
            'value' => $data,
            'generation' => $this->generation,
        ]);

        $fiber = ScheduleSession::currentFiberName();
        $turnId = $this->world?->recordStateWrite($this->actorKey, $key, $data, $fiber);
        $this->data[$key] = $data;
        $this->entryWriters[$key] = [
            'writerTurnId' => $turnId,
            'writerFiber' => $fiber,
        ];
    }

    #[\Override]
    public function evict(string $key): void
    {
        $this->seams?->point(Seams::CACHE_EVICT, [
            'key' => $this->actorKey,
            'stateName' => $this->stateName,
            'property' => $key,
            'generation' => $this->generation,
        ]);

        unset($this->data[$key], $this->entryWriters[$key]);
        $this->world?->recordCacheEvict($this->actorKey, $key, ScheduleSession::currentFiberName());
    }

    #[\Override]
    public function reset(): void
    {
        $this->seams?->point(Seams::CACHE_RESET, [
            'key' => $this->actorKey,
            'stateName' => $this->stateName,
            'generation' => $this->generation,
        ]);

        $entriesBeforeReset = [];
        foreach ($this->data as $property => $value) {
            $writer = $this->entryWriters[$property] ?? ['writerTurnId' => null, 'writerFiber' => null];
            $entriesBeforeReset[$property] = [
                'value' => $value,
                'writerTurnId' => $writer['writerTurnId'],
                'writerFiber' => $writer['writerFiber'],
            ];
        }

        $this->world?->recordCacheReset($this->actorKey, $entriesBeforeReset, ScheduleSession::currentFiberName());
        $this->data = [];
        $this->entryWriters = [];
    }

    #[\Override]
    public function flushCache(): void
    {
        $this->seams?->point(Seams::CACHE_FLUSH, [
            'key' => $this->actorKey,
            'stateName' => $this->stateName,
            'generation' => $this->generation,
        ]);

        $this->world?->writePersistedCache(
            $this->actorKey,
            $this->stateName,
            $this->data,
            $this->generation,
            ScheduleSession::currentFiberName(),
        );
    }

    #[\Override]
    public function hasKey(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    #[\Override]
    public function clearActor(string $daprType, string $actorId): void
    {
        $targetKey = ActorWorld::keyFor($daprType, $actorId);
        $fiber = ScheduleSession::currentFiberName();

        try {
            $this->seams?->point(Seams::CACHE_CLEAR_ACTOR, [
                'key' => $targetKey,
                'type' => $daprType,
                'id' => $actorId,
            ]);
        } catch (Throwable $error) {
            $this->world?->recordFailedCacheClear($daprType, $actorId, $fiber);

            throw $error;
        }

        $this->world?->clearPersistedCache($daprType, $actorId, $fiber);
    }
}
