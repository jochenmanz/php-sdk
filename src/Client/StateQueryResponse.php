<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
final readonly class StateQueryResponse
{
    /**
     * @internal
     *
     * @param list<StateQueryResult> $results
     * @param string|null $token the next page is read with `'page' => ['token' => $token]` in the query
     */
    public function __construct(
        public array $results = [],
        #[\SensitiveParameter]
        public ?string $token = null,
    ) {}
}
