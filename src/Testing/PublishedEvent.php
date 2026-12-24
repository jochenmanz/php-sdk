<?php

declare(strict_types=1);

namespace Dapr\Testing;

/**
 * An event published to {@see FakeSidecar}.
 */
final readonly class PublishedEvent
{
    /**
     * @internal
     *
     * @param mixed $data decoded JSON payload, or the raw body string for non-JSON content types
     * @param array<array-key, mixed> $metadata
     */
    public function __construct(
        public string $pubsubName,
        public string $topic,
        public mixed $data,
        public string $contentType = 'application/json',
        public array $metadata = [],
    ) {}
}
