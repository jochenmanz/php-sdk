<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQueryResult
{
    public function __construct(
        public string $key,
        public mixed $data = null,
        public ?string $etag = null,
        public ?string $error = null,
    ) {}
}
