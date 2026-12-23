<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class BindingRequest
{
    public function __construct(
        public string $bindingName,
        public string $operation,
        public ?string $data = null,
        public array $metadata = [],
    ) {}
}
