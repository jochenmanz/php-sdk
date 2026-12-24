<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * @template-covariant T = mixed
 */
final readonly class BindingResponse
{
    /**
     * @internal
     *
     * @param T $data
     * @param array<array-key, array<array-key, string>> $metadata the response headers, which carry the component's metadata
     */
    public function __construct(
        public mixed $data,
        public array $metadata,
    ) {}
}
