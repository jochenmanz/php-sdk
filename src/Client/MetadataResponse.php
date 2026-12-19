<?php

declare(strict_types=1);

namespace Dapr\Client;

#[\AllowDynamicProperties]
class MetadataResponse
{
    /**
     * @param RegisteredActor[] $actors
     * @param RegisteredComponent[] $components
     */
    public function __construct(
        public string $id,
        public array $actors,
        public array $extended,
        public array $components,
    ) {}
}
