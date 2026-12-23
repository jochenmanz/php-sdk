<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class BindingRequest
{
    /**
     * @param string $operation operation of the component, such as `create`, `get` or `list`
     * @param array<string, string|int|float|bool> $metadata settings of the operation, sent as strings (`true` becomes
     *                                                       `'true'`)
     */
    public function __construct(
        public string $bindingName,
        public string $operation,
        public ?string $data = null,
        public array $metadata = [],
    ) {}
}
