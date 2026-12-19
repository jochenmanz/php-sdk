<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

final readonly class IndexInfo
{
    /** @param array<string, string> $properties */
    public function __construct(
        public string $index,
        public string $documentCount = '0',
        public array $properties = [],
    ) {}

    /** @param array<array-key, mixed> $value */
    public static function fromArray(array $value): self
    {
        return new self(
            AlphaResponse::string($value, 'index'),
            AlphaResponse::count($value, 'documentCount') ?? '0',
            AlphaResponse::strings($value, 'properties'),
        );
    }
}
