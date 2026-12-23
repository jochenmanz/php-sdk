<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQueryResponse
{
    /**
     * @param list<StateQueryResult> $results
     * @param string|null $token pass it to {@see StateQueryPagination} to read the next page
     */
    public function __construct(
        public array $results = [],
        #[\SensitiveParameter]
        public ?string $token = null,
    ) {}
}
