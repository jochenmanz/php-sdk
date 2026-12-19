<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Helpers\Hydrator;

/**
 * One key of a bulk state read. A key the store has no value for is not `found`; a key the store failed to read
 * carries the store's `error` instead of a value.
 */
final readonly class BulkStateItem
{
    public function __construct(
        public string $key,
        public mixed $value = null,
        public ?string $etag = null,
        public bool $found = false,
        public ?string $error = null,
    ) {}

    /**
     * The value hydrated into `$as`, such as a class with `fromArray()`.
     */
    public function getValue(string $as = 'mixed'): mixed
    {
        return Hydrator::hydrate($as, $this->value);
    }
}
