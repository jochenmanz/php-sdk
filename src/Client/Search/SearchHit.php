<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class SearchHit
{
    /**
     * @internal
     *
     * @param array<string, string> $highlights
     */
    public function __construct(
        public SearchDocument $document,
        public float $score,
        public array $highlights = [],
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            SearchDocument::fromArray(AlphaResponse::object($value, 'document')),
            AlphaResponse::number($value, 'score'),
            AlphaResponse::strings($value, 'highlights'),
        );
    }
}
