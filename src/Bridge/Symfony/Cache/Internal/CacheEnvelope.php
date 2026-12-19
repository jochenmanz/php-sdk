<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache\Internal;

use Dapr\Bridge\Symfony\Cache\DaprCacheItem;

/**
 * The stored form of a cache entry: its serialized value, codec version and HMAC signature.
 *
 * Every stored entry comes from a store anyone may have written to, so decoding checks its shape and signature and
 * restores only complete values. Encoding refuses values whose serialization the pool cannot vouch for. Performs no
 * I/O.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — validates untrusted stored payloads before restoring them
final readonly class CacheEnvelope
{
    private const int CODEC = 1;

    public function __construct(
        private string $storeName,
        private string $prefix,
        #[\SensitiveParameter]
        private ?string $serializationKey,
    ) {
        if ($this->serializationKey === '') {
            throw new \InvalidArgumentException('The cache serialization key must be non-empty when configured.');
        }
    }

    /**
     * The payload to store for `$item`, or null when its value cannot be cached.
     *
     * @return array{value: string, expiration: int|null, codec: int, signature: string}|null
     */
    public function encode(DaprCacheItem $item): ?array
    {
        $payload = $item->toPayload();
        // Without a serialization key an entry is data only: no object, an enum case included
        if (
            self::hasUnsupportedValue($payload['value'])
            || $this->serializationKey === null && ValueGraph::any($payload['value'], is_object(...))
        ) {
            return null;
        }
        try {
            $serialized = serialize($payload['value']);
        } catch (\Throwable) {
            return null;
        }

        return [
            'value' => base64_encode($serialized),
            'expiration' => $payload['expiration'],
            'codec' => self::CODEC,
            'signature' => $this->signature($item->getKey(), $serialized, $payload['expiration']),
        ];
    }

    /**
     * Reads a stored entry, whose shape, signature and serialization come from a store anyone may have written to.
     *
     * @return array{value: mixed, expiration: int|null}|null The entry's payload, or null when it is absent,
     *     malformed, not authentic or corrupt
     */
    public function decode(string $key, mixed $payload): ?array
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
     * The value graph holds something a cache entry must not carry: an object whose serialization the pool cannot
     * vouch for, or a resource.
     */
    private static function hasUnsupportedValue(mixed $value): bool
    {
        return ValueGraph::any($value, static function (mixed $node): bool {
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

    private function signature(string $key, string $serialized, ?int $expiration): string
    {
        return hash_hmac(
            'sha256',
            serialize([$this->storeName, $this->prefix, $key, $expiration, $serialized]),
            $this->serializationKey ?? '',
        );
    }

    /**
     * The serialized value of a versioned entry, or null when the entry is malformed or not authentic.
     *
     * @param array<array-key, mixed> $envelope
     */
    private function verifiedSerialization(string $key, array $envelope, ?int $expiration): ?string
    {
        if ($envelope['codec'] !== self::CODEC || !is_string($envelope['value'] ?? null)) {
            return null;
        }
        $serialized = base64_decode($envelope['value'], true);
        if ($serialized === false) {
            return null;
        }
        if ($this->serializationKey === null) {
            // Unsigned bytes are restored without classes, and any object they hold is refused afterwards
            return $serialized;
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
            // Unsigned, every object is refused: `allowed_classes => false` still restores enum cases, and turns other
            // objects into incomplete classes. Signed, only a class that is not available is.
            $refused = $this->serializationKey === null
                ? is_object(...)
                : static fn(mixed $node): bool => $node instanceof \__PHP_Incomplete_Class;
            if (ValueGraph::any($value, $refused)) {
                throw new \UnexpectedValueException('Unsupported object in cache value');
            }

            return $value;
        } finally {
            restore_error_handler();
        }
    }
}
