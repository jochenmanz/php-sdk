<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use Dapr\Exceptions\IllegalStateTransition;

/**
 * Tracks the ETags observed by `StateManager::loadObject()` and whether a subsequent save has spent them.
 * Dapr does not return new ETags on write, so spent ETags can only be refreshed by reloading the object.
 *
 * @internal
 */
final readonly class ObjectEtags
{
    /**
     * @param array<string, string|null> $etags by property name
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
            // Dapr returns no new ETags for a write, so the store would refuse the save as a conflict.
            throw new IllegalStateTransition(
                "{$className} was saved since it was loaded, so its ETags are spent. Call loadObject() again before saving it with first-write consistency.",
            );
        }
    }

    public function spend(): self
    {
        if (!array_any($this->etags, static fn(?string $etag): bool => $etag !== null && $etag !== '')) {
            return $this;
        }

        return new self($this->etags, spent: true, prefix: $this->prefix);
    }
}
