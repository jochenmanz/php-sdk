<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Client\Handlers\StateHandler;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

// @mago-expect lint:too-many-methods — PSR-6 CacheItemPoolInterface requires 11 public methods by spec
// @mago-expect lint:cyclomatic-complexity — Validate decoded state payloads before hydrating cache items
class DaprCachePool implements CacheItemPoolInterface
{
    private const string KEY_PATTERN = '/^[A-Za-z0-9_.-]+$/';

    /** @var DaprCacheItem[] */
    private array $deferred = [];

    public function __construct(
        private StateHandler $state,
        private string $storeName = 'statestore',
        private string $prefix = 'cache:',
    ) {}

    public function getItem(string $key): CacheItemInterface
    {
        $this->assertValidKey($key);

        // StateHandler returns mixed because state stores can deserialize arbitrary values.
        // @mago-expect analysis:mixed-assignment — Narrow the deserialized state payload below.
        $payload = $this->state->getState(storeName: $this->storeName, key: $this->prefix . $key);

        if ($payload === null) {
            return new DaprCacheItem($key);
        }

        $encoded = json_encode($payload);
        if ($encoded === false) {
            return new DaprCacheItem($key);
        }

        // @mago-expect analysis:mixed-assignment — JSON decoding returns mixed until its shape is checked.
        $data = json_decode($encoded, true);
        if (
            !is_array($data)
            || (array_key_exists('expiration', $data)
                && $data['expiration'] !== null
                && !is_int($data['expiration']))
        ) {
            return new DaprCacheItem($key);
        }

        return DaprCacheItem::fromPayload($key, [
            'value' => $data['value'] ?? null,
            'expiration' => is_int($data['expiration'] ?? null) ? $data['expiration'] : null,
        ]);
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

        $this->state->deleteState(storeName: $this->storeName, key: $this->prefix . $key);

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

        $payload = $item->toPayload();
        $metadata = $this->resolveTtlMetadata($item);

        $this->state->saveState(
            storeName: $this->storeName,
            key: $this->prefix . $item->getKey(),
            value: $payload,
            metadata: $metadata,
        );

        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        if (!$item instanceof DaprCacheItem) {
            return false;
        }

        $this->deferred[$item->getKey()] = $item;

        return true;
    }

    public function commit(): bool
    {
        foreach ($this->deferred as $item) {
            $this->save($item);
        }

        $this->deferred = [];

        return true;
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
