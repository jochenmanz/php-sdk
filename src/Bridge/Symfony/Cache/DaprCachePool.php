<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use Dapr\Client\Handlers\StateHandler;
use Dapr\State\StateItem;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

// @mago-expect lint:too-many-methods — PSR-6 CacheItemPoolInterface requires 11 public methods by spec
// @mago-expect lint:cyclomatic-complexity — Validate decoded state payloads before hydrating cache items
// @mago-expect lint:kan-defect — PSR-6 operations include validation of untrusted versioned state.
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

    public function __construct(
        private StateHandler $state,
        private string $storeName = 'statestore',
        private string $prefix = 'cache:',
        #[\SensitiveParameter]
        private ?string $serializationKey = null,
    ) {
        if ($this->serializationKey === '') {
            throw new \InvalidArgumentException('The cache serialization key must be non-empty when configured.');
        }
    }

    public function getItem(string $key): CacheItemInterface
    {
        $this->assertValidKey($key);

        // StateHandler returns mixed because state stores can deserialize arbitrary values.
        // @mago-expect analysis:mixed-assignment — Validated by decodeEnvelope().
        $payload = $this->state->get($this->storeName, $this->prefix . $key)->value;
        $data = $this->decodeEnvelope($key, $payload);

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
            if (!$this->save($queued[0])) {
                $success = false;
                continue;
            }
            if (($this->deferred[$key] ?? null) === $queued) {
                unset($this->deferred[$key]);
            }
        }

        return $success;
    }

    /**
     * The value graph holds something a cache entry must not carry: an object whose serialization the pool cannot
     * vouch for, or a resource.
     */
    private function hasUnsupportedValue(mixed $value): bool
    {
        return $this->anyNode($value, static function (mixed $node): bool {
            if (is_object($node)) {
                $internal = new \ReflectionClass($node)->isInternal();
                // Internal containers can hide values from the property walk and manufacture
                // serialization output. Only the fixed date representations are supported.
                if (
                    $internal
                    && !in_array($node::class, [\stdClass::class, \DateTime::class, \DateTimeImmutable::class], true)
                ) {
                    return true;
                }
                // User hooks can manufacture resources or arbitrarily deep data after inspection.
                if (
                    !$internal
                    && (
                        method_exists($node, '__serialize')
                        || method_exists($node, '__sleep')
                        || $node instanceof \Serializable
                    )
                ) {
                    return true;
                }
            }

            return is_resource($node) || gettype($node) === 'resource (closed)';
        });
    }

    /**
     * The value graph holds a class that could not be restored by unserialize().
     */
    private function hasIncompleteValue(mixed $value): bool
    {
        return $this->anyNode($value, static fn(mixed $node): bool => $node instanceof \__PHP_Incomplete_Class);
    }

    /**
     * Depth-first walk over arrays and object properties that stops at the first node `$isBad` accepts. The walk is
     * bounded without calling serialization hooks or property accessors: each object is visited once, so cyclic
     * graphs end, and a graph that is too deep or too large counts as bad.
     *
     * @param \Closure(mixed): bool $isBad
     */
    private function anyNode(
        mixed $value,
        \Closure $isBad,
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
        if ($depth > 128 || $isBad($value)) {
            return true;
        }
        if (is_array($value) || is_object($value)) {
            // @mago-expect analysis:invalid-type-cast — Inspect private properties without invoking user methods.
            // @mago-expect analysis:mixed-assignment — Cache values can contain arbitrary nested values.
            foreach ((array) $value as $child) {
                if ($this->anyNode($child, $isBad, $depth + 1, $seen, $work)) {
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

    /**
     * Reads a stored entry, whose shape, signature and serialization come from a store anyone may have written to.
     *
     * @return array{value: mixed, expiration: int|null}|null The entry's payload, or null when it is absent,
     *     malformed, not authentic or corrupt
     */
    private function decodeEnvelope(string $key, mixed $payload): ?array
    {
        if (
            !is_array($payload)
            || !array_key_exists('value', $payload)
            || array_key_exists('expiration', $payload)
            && $payload['expiration'] !== null
            && !is_int($payload['expiration'])
        ) {
            return null;
        }

        $expiration = is_int($payload['expiration'] ?? null) ? $payload['expiration'] : null;
        if (!array_key_exists('codec', $payload)) {
            // A codec-less entry carries no signature to verify. With a serialization key configured, anyone who can
            // write to the store could plant one, so it is a miss; without a key the legacy read stays supported.
            return (
                $this->serializationKey === null ? ['value' => $payload['value'], 'expiration' => $expiration] : null
            );
        }
        $serialized = $this->verifiedSerialization($key, $payload, $expiration);
        if ($serialized === null) {
            return null;
        }
        try {
            return ['value' => $this->unserializeComplete($serialized), 'expiration' => $expiration];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The serialized value of a versioned entry, or null when the entry is malformed or not authentic.
     *
     * @param array<array-key, mixed> $envelope
     */
    private function verifiedSerialization(string $key, array $envelope, ?int $expiration): ?string
    {
        if ($envelope['codec'] !== 1 || !is_string($envelope['value'] ?? null)) {
            return null;
        }
        $serialized = base64_decode($envelope['value'], true);
        if ($serialized === false) {
            return null;
        }
        if ($this->serializationKey === null) {
            return preg_match('/[OC]:\d+:"/', $serialized) === 1 ? null : $serialized;
        }

        return is_string($envelope['signature'] ?? null)
        && hash_equals($this->signature($key, $serialized, $expiration), $envelope['signature'])
            ? $serialized
            : null;
    }

    /**
     * @throws \Throwable When the bytes are corrupt or restore to a class that is not available
     */
    private function unserializeComplete(string $serialized): mixed
    {
        // Warnings (including trailing bytes) are corrupt entries, not application errors.
        set_error_handler(static function (): never {
            throw new \UnexpectedValueException('Invalid cache serialization');
        });
        try {
            // @mago-expect analysis:mixed-assignment — Serialized cache values are intentionally mixed.
            $value = unserialize($serialized, ['allowed_classes' => $this->serializationKey !== null]);
            if ($this->hasIncompleteValue($value)) {
                throw new \UnexpectedValueException('Incomplete class in cache value');
            }

            return $value;
        } finally {
            restore_error_handler();
        }
    }

    private function assertValidKey(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException("Invalid cache key: {$key}");
        }
    }
}
