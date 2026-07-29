<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Psr\Cache\CacheItemInterface;

class DaprCacheItem implements CacheItemInterface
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
        $this->expiration = $expiration !== null
            ? DateTimeImmutable::createFromInterface($expiration)
            : null;

        return $this;
    }

    public function expiresAfter(DateInterval|int|null $time): static
    {
        $this->expiration = match (true) {
            $time === null => null,
            $time instanceof DateInterval => new DateTimeImmutable('now + ' . $this->intervalToSeconds($time) . ' seconds'),
            default => new DateTimeImmutable("now + {$time} seconds"),
        };

        return $this;
    }

    // @mago-expect lint:no-boolean-flag-parameter — internal helper for DaprCachePool
    public function setHit(bool $isHit): static
    {
        $this->isHit = $isHit;

        return $this;
    }

    public function getExpiration(): ?DateTimeImmutable
    {
        return $this->expiration;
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

        if (isset($payload['expiration'])) {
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

    private function intervalToSeconds(DateInterval $interval): int
    {
        $ref = new DateTimeImmutable();
        $end = $ref->add($interval);

        return (int) ($end->getTimestamp() - $ref->getTimestamp());
    }
}
