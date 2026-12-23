<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache\Internal;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Psr\Cache\CacheItemInterface;

/**
 * @internal
 */
final class DaprCacheItem implements CacheItemInterface
{
    private mixed $value = null;
    private bool $isHit = false;
    private ?DateTimeImmutable $expiration = null;

    public function __construct(
        private readonly string $key,
    ) {}

    public function getKey(): string
    {
        return $this->key;
    }

    public function get(): mixed
    {
        return $this->isHit ? $this->value : null;
    }

    public function isHit(): bool
    {
        return $this->isHit;
    }

    public function set(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    public function expiresAt(?DateTimeInterface $expiration): static
    {
        $this->expiration = $expiration !== null ? DateTimeImmutable::createFromInterface($expiration) : null;

        return $this;
    }

    public function expiresAfter(DateInterval|int|null $time): static
    {
        $this->expiration = match (true) {
            $time === null => null,
            $time instanceof DateInterval => new DateTimeImmutable()->add($time),
            // Zero or a negative number expires the item at once
            default => new DateTimeImmutable(sprintf('%+d seconds', $time)),
        };

        return $this;
    }

    public function setHit(bool $isHit): static
    {
        $this->isHit = $isHit;

        return $this;
    }

    public function getExpiration(): ?DateTimeImmutable
    {
        return $this->expiration;
    }

    /**
     * Whole seconds until the item expires, zero or less once it has; null for an item that never does.
     */
    public function secondsLeft(): ?int
    {
        return $this->expiration === null ? null : $this->expiration->getTimestamp() - time();
    }

    public function isExpired(): bool
    {
        return $this->expiration !== null && $this->expiration < new DateTimeImmutable();
    }

    /** @return array{value: mixed, expiration: int|null} */
    public function toPayload(): array
    {
        return [
            'value' => $this->value,
            'expiration' => $this->expiration?->getTimestamp(),
        ];
    }

    /** @param array{value: mixed, expiration: int|null} $payload */
    public static function fromPayload(string $key, array $payload): self
    {
        $item = new self($key);
        $item->value = $payload['value'] ?? null;

        if (array_key_exists('expiration', $payload) && $payload['expiration'] !== null) {
            $item->expiration = new DateTimeImmutable('@' . $payload['expiration']);
        }

        if ($item->isExpired()) {
            $item->isHit = false;
            $item->value = null;

            return $item;
        }

        $item->isHit = true;

        return $item;
    }
}
