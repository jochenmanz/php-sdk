<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use Dapr\Exceptions\StaleObjectEtags;

/**
 * Tracks the ETags observed by `StateManager::loadObject()` and whether a subsequent save has spent them.
 * Dapr does not return new ETags on write, so spent ETags can only be refreshed by reloading the object.
 *
 * @internal
 */
final readonly class ObjectEtags
{
    /**
     * @param array<string, int|string|null> $etags
     * @param string $prefix key prefix the ETags were loaded under (ETags apply only to those keys)
     */
    public function __construct(
        public array $etags,
        public bool $spent = false,
        public string $prefix = '',
    ) {}

    public function assertFresh(string $className): void
    {
        if ($this->spent) {
            throw new StaleObjectEtags($className);
        }
    }

    public function spend(): self
    {
        if (!array_any($this->etags, static fn(int|string|null $etag): bool => $etag !== null && $etag !== '')) {
            return $this;
        }

        return new self($this->etags, spent: true, prefix: $this->prefix);
    }
}
