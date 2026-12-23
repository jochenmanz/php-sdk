<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Bridge\Symfony\Cache\Internal\CacheEnvelope;
use Dapr\Bridge\Symfony\Cache\Internal\DaprCacheItem;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

// @mago-expect lint:too-many-methods — PSR-6 CacheItemPoolInterface requires 11 public methods by spec
// @mago-expect lint:cyclomatic-complexity — PSR-6 deferred entries are read back, superseded and committed per key
final class DaprCachePool implements CacheItemPoolInterface
{
    private const string KEY_PATTERN = '/^[A-Za-z0-9_.-]+$/D';

    /**
     * Deferred entries keyed by cache key alongside their enqueue generation. Because another task may modify or
     * delete an entry while a commit suspends, the generation lets commit() detect superseded entries.
     *
     * @var array<string, array{DaprCacheItem, int}>
     */
    private array $deferred = [];
    private int $generation = 0;

    private readonly CacheEnvelope $envelope;

    public function __construct(
        private StateHandler $state,
        private string $storeName = 'statestore',
        private string $prefix = 'cache:',
        #[\SensitiveParameter]
        ?string $serializationKey = null,
    ) {
        $this->envelope = new CacheEnvelope($storeName, $prefix, $serializationKey);
    }

    public function getItem(string $key): CacheItemInterface
    {
        $this->assertValidKey($key);
        $queued = $this->deferred[$key][0] ?? null;
        if ($queued !== null) {
            return DaprCacheItem::fromPayload($key, $queued->toPayload());
        }

        // @mago-expect analysis:mixed-assignment — Validated by CacheEnvelope::decode().
        $payload = $this->state->get($this->storeName, $this->prefix . $key)->value;
        $data = $this->envelope->decode($key, $payload);

        return $data === null ? new DaprCacheItem($key) : DaprCacheItem::fromPayload($key, $data);
    }

    /**
     * @param array<string> $keys
     *
     * @return array<array-key, CacheItemInterface> by key, which PHP turns into an integer if it is numeric
     */
    public function getItems(array $keys = []): array
    {
        $items = [];
        foreach ($keys as $key) {
            $items[$key] = $this->getItem($key);
        }

        return $items;
    }

    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    public function clear(): bool
    {
        $this->deferred = [];

        // Dapr state stores do not provide portable key enumeration for a pool namespace.
        return false;
    }

    public function deleteItem(string $key): bool
    {
        $this->assertValidKey($key);

        unset($this->deferred[$key]);

        $this->state->delete($this->storeName, $this->prefix . $key);

        return true;
    }

    public function deleteItems(array $keys): bool
    {
        foreach ($keys as $key) {
            $this->deleteItem($key);
        }

        return true;
    }

    public function save(CacheItemInterface $item): bool
    {
        if (!$item instanceof DaprCacheItem) {
            return false;
        }
        $this->assertValidKey($item->getKey());
        // Supersede any deferred entry for this key so a subsequent commit() will not overwrite this save.
        unset($this->deferred[$item->getKey()]);

        return $this->write($item);
    }

    private function write(DaprCacheItem $item): bool
    {
        $payload = $this->envelope->encode($item);
        if ($payload === null) {
            return false;
        }
        $ttl = $item->secondsLeft();
        if ($ttl !== null && $ttl <= 0) {
            // State stores interpret TTL 0 as persistent (no expiry), so delete already-expired items instead.
            $this->state->delete($this->storeName, $this->prefix . $item->getKey());

            return true;
        }

        $this->state->save(
            $this->storeName,
            new StateItem(
                $this->prefix . $item->getKey(),
                $payload,
                metadata: $ttl === null
                    ? []
                    : [
                        'ttlInSeconds' => (string) $ttl,
                    ],
            ),
        );

        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        if (!$item instanceof DaprCacheItem) {
            return false;
        }
        $this->assertValidKey($item->getKey());
        if ($this->envelope->encode($item) === null) {
            return false;
        }

        $this->deferred[$item->getKey()] = [$item, ++$this->generation];

        return true;
    }

    public function commit(): bool
    {
        $success = true;
        foreach ($this->deferred as $key => $queued) {
            // Another task may have modified or removed this key while an earlier save suspended.
            if (($this->deferred[$key] ?? null) !== $queued) {
                continue;
            }
            // Clear only acknowledged saves matching the generation we wrote; exceptions keep entries retryable.
            if (!$this->write($queued[0])) {
                $success = false;
                continue;
            }
            if (($this->deferred[$key] ?? null) === $queued) {
                unset($this->deferred[$key]);
            }
        }

        return $success;
    }

    private function assertValidKey(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidCacheKey("Invalid cache key: {$key}");
        }
    }
}
