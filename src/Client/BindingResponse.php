<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * @template-covariant T = mixed
 */
final readonly class BindingResponse
{
    /**
     * @param T $data
     * @param array<array-key, array<array-key, string>> $metadata the response headers, which carry the component's metadata
     */
    public function __construct(
        public BindingRequest $request,
        public mixed $data,
        public array $metadata,
    ) {}
}
