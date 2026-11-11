<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

/**
 * The ETags `StateManager::loadObject()` saw for one object, and whether a save has used them up since. Dapr answers a
 * save with no new ETag, so spent ETags can only be replaced by loading the object again.
 *
 * @internal
 */
final readonly class ObjectEtags
{
    /**
     * @param array<string, int|string|null> $etags By property name
     */
    public function __construct(
        public array $etags,
        public bool $spent = false,
    ) {}

    public function spend(): self
    {
        return new self($this->etags, spent: true);
    }
}
