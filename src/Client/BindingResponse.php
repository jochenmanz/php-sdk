<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * @template T
 */
final readonly class BindingResponse
{
    /**
     * @param T $data
     */
    public function __construct(
        public BindingRequest $request,
        public mixed $data,
        public array $metadata,
    ) {}
}
