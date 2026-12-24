<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache\Internal;

use Dapr\Helpers\Internal\Secret;

/**
 * Envelope format for cached entries: serialized payload, codec version, and HMAC signature.
 *
 * Treats stored entries as untrusted input, verifying shape and signature before unserializing and rejecting values
 * whose serialization cannot be safely validated. Performs no I/O.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — validates untrusted stored payloads before restoring them
final readonly class CacheEnvelope
{
    private const int CODEC = 1;
    /** Symfony's class for a value together with its expiry and its tags. */
    private const string WRAPPER = "\xA9";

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
     * @return array{value: string, expiration: int|null, codec: int, signature: string}|null
     */
    public function encode(string $key, mixed $value, ?int $expiration): ?array
    {
        // @mago-expect analysis:mixed-assignment — A cache takes any value.
        $content = self::content($value);
        // Without a serialization key, allow data-only values (reject all objects, including enum cases).
        if (
            self::hasUnsupportedValue($content)
            || $this->serializationKey === null && ValueGraph::any($content, is_object(...))
        ) {
            return null;
        }
        try {
            $serialized = serialize($value);
        } catch (\Throwable) {
            return null;
        }

        return [
            'value' => base64_encode($serialized),
            'expiration' => $expiration,
            'codec' => self::CODEC,
            'signature' => $this->signature($key, $serialized, $expiration),
        ];
    }

    /**
     * What the application has stored, without the wrapper that Symfony puts around some values.
     */
    private static function content(mixed $value): mixed
    {
        return is_object($value) && $value::class === self::WRAPPER ? $value->value : $value;
    }

    /**
     * What the wrapper adds, such as the tags.
     */
    private static function metadata(mixed $value): mixed
    {
        return is_object($value) && $value::class === self::WRAPPER ? $value->metadata : null;
    }

    /**
     * @return array{value: mixed}|null `null` if the entry is absent, expired, malformed, unauthenticated or corrupt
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
        if ($expiration !== null && $expiration <= time()) {
            return null; // not every store deletes expired keys
        }
        if (!array_key_exists('codec', $payload)) {
            // Unsigned legacy entries without a codec cannot be authenticated; reject when a signing key is set.
            return $this->serializationKey === null ? ['value' => $payload['value']] : null;
        }
        $serialized = $this->verifiedSerialization($key, $payload, $expiration);
        if ($serialized === null) {
            return null;
        }
        try {
            return ['value' => $this->unserializeComplete($serialized)];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Returns whether the value graph contains a resource or an object whose serialization cannot be validated.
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
            // Unsigned bytes are restored without classes; objects are rejected below.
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
            $value = unserialize($serialized, [
                'allowed_classes' => $this->serializationKey !== null ?: [self::WRAPPER],
            ]);
            // Without a key, reject all objects (allowed_classes => false still restores enums and incomplete classes).
            // With a key, reject only unavailable classes (__PHP_Incomplete_Class).
            $refused = $this->serializationKey === null
                ? is_object(...)
                : static fn(mixed $node): bool => $node instanceof \__PHP_Incomplete_Class;
            if (ValueGraph::any(self::content($value), $refused) || ValueGraph::any(self::metadata($value), $refused)) {
                throw new \UnexpectedValueException('Unsupported object in cache value');
            }

            return $value;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [...get_object_vars($this), 'serializationKey' => Secret::hide($this->serializationKey)];
    }
}
