<?php

declare(strict_types=1);

namespace Dapr\Client\Search;

use Dapr\Client\Internal\AlphaResponse;

final readonly class SearchResult
{
    /** @param list<SearchHit> $hits */
    public function __construct(
        public array $hits,
        public ?string $totalHits = null,
        #[\SensitiveParameter]
        public ?string $continuationToken = null,
        public string $totalHitsRelation = 'TOTAL_HITS_RELATION_UNSPECIFIED',
    ) {}

    /** @param array<array-key, mixed> $value */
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
