<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Helpers\Internal\Hydrator;

/**
 * Single entry from a bulk state read. Missing keys have `$found === false`; keys that failed to load populate
 * `$error` instead of `$value`.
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

    public function getValue(string $as = 'mixed'): mixed
    {
        return Hydrator::hydrate($as, $this->value);
    }
}
