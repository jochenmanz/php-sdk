<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQueryResponse
{
    public function __construct(
        public array $results = [],
        #[\SensitiveParameter]
        public ?string $token = null,
    ) {}
}
