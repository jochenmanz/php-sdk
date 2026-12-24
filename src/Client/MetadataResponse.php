<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class MetadataResponse
{
    /**
     * @internal
     *
     * @param string $id the app ID
     * @param list<RegisteredActor> $actors
     * @param array<string, mixed> $extended attributes by name: those the app has set with `metadata->set()` and the
     *                                          sidecar's own, such as `daprRuntimeVersion`
     * @param list<RegisteredComponent> $components
     */
    public function __construct(
        public string $id,
        public array $actors,
        public array $extended,
        public array $components,
    ) {}
}
