<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class SearchResult
{
    /**
     * @internal
     *
     * @param list<SearchHit> $hits
     * @param string|null $totalHits a decimal string, because the 64-bit unsigned count may not fit a PHP integer
     */
    public function __construct(
        public array $hits,
        public ?string $totalHits = null,
        #[\SensitiveParameter]
        public ?string $continuationToken = null,
        public string $totalHitsRelation = 'TOTAL_HITS_RELATION_UNSPECIFIED',
    ) {}

    /**
     * @param array<array-key, mixed> $value
     *
     * @internal reads the sidecar's answer
     */
    public static function fromArray(array $value): self
    {
        return new self(
            array_map(SearchHit::fromArray(...), AlphaResponse::objects($value, 'hits')),
            AlphaResponse::count($value, 'totalHits'),
            is_string($value['continuationToken'] ?? null) ? $value['continuationToken'] : null,
            AlphaResponse::string($value, 'totalHitsRelation', 'TOTAL_HITS_RELATION_UNSPECIFIED'),
        );
    }
}
