<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Bridge\Symfony\Cache\Internal\CacheEnvelope;
use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * PSR-6 pool over a Dapr state store. {@see CacheEnvelope} encodes, signs and verifies the stored entries.
 */
// @mago-expect lint:too-many-methods — PSR-6 CacheItemPoolInterface requires 11 public methods by spec
// @mago-expect lint:cyclomatic-complexity — PSR-6 deferred entries are read back, superseded and committed per key
class DaprCachePool implements CacheItemPoolInterface
{
    private const string KEY_PATTERN = '/^[A-Za-z0-9_.-]+$/';

    /**
     * The deferred entries by key, each with the generation it was queued in. Another task may queue, replace or
     * remove an entry while a commit waits for the sidecar; the generation tells a commit whether the entry it holds
     * is still the one queued.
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
        // A deferred entry is what the pool holds for the key until commit() sends it
        $queued = $this->deferred[$key][0] ?? null;
        if ($queued !== null) {
            return DaprCacheItem::fromPayload($key, $queued->toPayload());
        }

        // StateHandler returns mixed because state stores can deserialize arbitrary values.
        // @mago-expect analysis:mixed-assignment — Validated by CacheEnvelope::decode().
        $payload = $this->state->get($this->storeName, $this->prefix . $key)->value;
        $data = $this->envelope->decode($key, $payload);

        return $data === null ? new DaprCacheItem($key) : DaprCacheItem::fromPayload($key, $data);
    }

    public function getItems(array $keys = []): iterable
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
        // This save is newer than an entry still queued for the key: a later commit() must not send the older one
        unset($this->deferred[$item->getKey()]);

        return $this->write($item);
    }

    private function write(DaprCacheItem $item): bool
    {
        $payload = $this->envelope->encode($item);
        if ($payload === null) {
            return false;
        }
        $metadata = $this->resolveTtlMetadata($item);

        $this->state->save(
            $this->storeName,
            new StateItem($this->prefix . $item->getKey(), $payload, metadata: $metadata),
        );

        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        if (!$item instanceof DaprCacheItem) {
            return false;
        }
        $this->assertValidKey($item->getKey());
        // A value the pool cannot store is refused now, not at every later commit()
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
            // An earlier save of this commit waited for the sidecar: another task may have removed or replaced the
            // entry since. Only the entry still queued is sent.
            if (($this->deferred[$key] ?? null) !== $queued) {
                continue;
            }
            // Remove only acknowledged saves, and only the entry that was acknowledged. Exceptions leave this and
            // later entries retryable.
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

    private function resolveTtlMetadata(DaprCacheItem $item): array
    {
        $expiration = $item->getExpiration();

        if ($expiration === null) {
            return [];
        }

        $now = new \DateTimeImmutable();
        $diff = $expiration->getTimestamp() - $now->getTimestamp();

        return $diff > 0 ? ['ttlInSeconds' => (string) $diff] : ['ttlInSeconds' => '0'];
    }

    private function assertValidKey(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException("Invalid cache key: {$key}");
        }
    }
}
