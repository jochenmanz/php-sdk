<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Client\Handlers\StateHandler;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

// @mago-expect lint:too-many-methods — PSR-6 CacheItemPoolInterface requires 11 public methods by spec
// @mago-expect lint:cyclomatic-complexity — Validate decoded state payloads before hydrating cache items
// @mago-expect lint:kan-defect — PSR-6 operations include validation of untrusted versioned state.
class DaprCachePool implements CacheItemPoolInterface
{
    private const string KEY_PATTERN = '/^[A-Za-z0-9_.-]+$/';

    /** @var DaprCacheItem[] */
    private array $deferred = [];

    public function __construct(
        private StateHandler $state,
        private string $storeName = 'statestore',
        private string $prefix = 'cache:',
        private ?string $serializationKey = null,
    ) {}

    // @mago-expect lint:halstead — Authenticate and validate the wire envelope before restoring values.
    public function getItem(string $key): CacheItemInterface
    {
        $this->assertValidKey($key);

        // StateHandler returns mixed because state stores can deserialize arbitrary values.
        // @mago-expect analysis:mixed-assignment — Narrow the deserialized state payload below.
        $payload = $this->state->getState(storeName: $this->storeName, key: $this->prefix . $key);

        if ($payload === null) {
            return new DaprCacheItem($key);
        }

        // @mago-expect analysis:mixed-assignment — Validate the state boundary immediately below.
        $data = $payload;
        if (
            !is_array($data)
            || array_key_exists('expiration', $data) && $data['expiration'] !== null && !is_int($data['expiration'])
        ) {
            return new DaprCacheItem($key);
        }

        if (array_key_exists('codec', $data)) {
            if ($data['codec'] !== 1 || !is_string($data['value'] ?? null)) {
                return new DaprCacheItem($key);
            }
            $serialized = base64_decode($data['value'], true);
            if ($serialized === false) {
                return new DaprCacheItem($key);
            }
            $authenticated = $this->serializationKey !== null;
            if (!$authenticated && preg_match('/[OC]:\d+:"/', $serialized) === 1) {
                return new DaprCacheItem($key);
            }
            if (
                $authenticated
                && (
                    !is_string($data['signature'] ?? null)
                    || !hash_equals(
                        $this->signature(
                            $key,
                            $serialized,
                            is_int($data['expiration'] ?? null) ? $data['expiration'] : null,
                        ),
                        $data['signature'],
                    )
                )
            ) {
                return new DaprCacheItem($key);
            }
            try {
                // Warnings (including trailing bytes) are corrupt entries, not application errors.
                set_error_handler(static function (): never {
                    throw new \UnexpectedValueException('Invalid cache serialization');
                });
                try {
                    // @mago-expect analysis:mixed-assignment — Serialized cache values are intentionally mixed.
                    $value = unserialize($serialized, ['allowed_classes' => $authenticated]);
                    if ($this->hasIncompleteValue($value)) {
                        return new DaprCacheItem($key);
                    }
                    $data['value'] = $value;
                } finally {
                    restore_error_handler();
                }
            } catch (\Throwable) {
                return new DaprCacheItem($key);
            }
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
        if ($this->hasUnsupportedValue($payload['value'])) {
            return false;
        }
        try {
            $serialized = serialize($payload['value']);
            if ($this->serializationKey === null && preg_match('/[OC]:\d+:"/', $serialized) === 1) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }
        $payload['value'] = base64_encode($serialized);
        $payload['codec'] = 1;
        $payload['signature'] = $this->signature($item->getKey(), $serialized, $payload['expiration']);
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
        $success = true;
        foreach ($this->deferred as $key => $item) {
            // Remove only acknowledged saves. Exceptions leave this and later entries retryable.
            if ($this->save($item)) {
                unset($this->deferred[$key]);
                continue;
            }
            $success = false;
        }

        return $success;
    }

    private function hasUnsupportedValue(
        mixed $value,
        int $depth = 0,
        ?\SplObjectStorage $seen = null,
        int &$work = 0,
    ): bool {
        $seen ??= new \SplObjectStorage();
        if (++$work > 10_000) {
            return true;
        }
        if (is_object($value)) {
            if ($seen->offsetExists($value)) {
                return false;
            }
            $seen->offsetSet($value);
            // Internal containers can hide values from the property walk and manufacture
            // serialization output. Only the fixed date representations are supported.
            if (
                new \ReflectionClass($value)->isInternal()
                && !in_array($value::class, [\stdClass::class, \DateTime::class, \DateTimeImmutable::class], true)
            ) {
                return true;
            }
            // User hooks can manufacture resources or arbitrarily deep data after inspection.
            if (
                !new \ReflectionClass($value)->isInternal()
                && (
                    method_exists($value, '__serialize')
                    || method_exists($value, '__sleep')
                    || $value instanceof \Serializable
                )
            ) {
                return true;
            }
        }
        // Bound cyclic graphs without calling serialization hooks or property accessors.
        if ($depth > 128 || is_resource($value) || gettype($value) === 'resource (closed)') {
            return true;
        }
        if (is_array($value) || is_object($value)) {
            // @mago-expect analysis:invalid-type-cast — Inspect private properties without invoking user methods.
            // @mago-expect analysis:mixed-assignment — Cache values can contain arbitrary nested values.
            foreach ((array) $value as $child) {
                if ($this->hasUnsupportedValue($child, $depth + 1, $seen, $work)) {
                    return true;
                }
            }
        }
        return false;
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

    private function signature(string $key, string $serialized, ?int $expiration): string
    {
        return hash_hmac(
            'sha256',
            serialize([$this->storeName, $this->prefix, $key, $expiration, $serialized]),
            $this->serializationKey ?? '',
        );
    }

    private function hasIncompleteValue(
        mixed $value,
        int $depth = 0,
        ?\SplObjectStorage $seen = null,
        int &$work = 0,
    ): bool {
        $seen ??= new \SplObjectStorage();
        if (++$work > 10_000) {
            return true;
        }
        if (is_object($value)) {
            if ($seen->offsetExists($value)) {
                return false;
            }
            $seen->offsetSet($value);
        }
        if ($depth > 128 || $value instanceof \__PHP_Incomplete_Class) {
            return true;
        }
        if (is_array($value) || is_object($value)) {
            // @mago-expect analysis:invalid-type-cast — Inspect private properties too, without invoking user methods.
            // @mago-expect analysis:mixed-assignment — Recursively inspect arbitrary serialized values.
            foreach ((array) $value as $child) {
                if ($this->hasIncompleteValue($child, $depth + 1, $seen, $work)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function assertValidKey(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException("Invalid cache key: {$key}");
        }
    }
}
