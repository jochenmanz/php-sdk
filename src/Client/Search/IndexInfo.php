<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class IndexInfo
{
    /**
     * @internal
     *
     * @param string $documentCount a decimal string, because the 64-bit unsigned count may not fit a PHP integer
     * @param array<string, string> $properties
     */
    public function __construct(
        public string $index,
        public string $documentCount = '0',
        public array $properties = [],
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            AlphaResponse::string($value, 'index'),
            AlphaResponse::count($value, 'documentCount') ?? '0',
            AlphaResponse::strings($value, 'properties'),
        );
    }
}
