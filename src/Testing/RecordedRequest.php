<?php

declare(strict_types=1);

namespace Dapr\Testing;

use Dapr\Helpers\Internal\JsonHelper;

/**
 * A request recorded by {@see FakeSidecar}.
 */
final readonly class RecordedRequest
{
    /**
     * @internal
     *
     * @param string $path percent-encoded API path as sent (e.g., `/v1.0/invoke/orders/method/create`)
     * @param array<array-key, mixed> $query
     * @param array<string, string> $headers keyed by lowercased header name
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query,
        public array $headers,
        public string $body,
    ) {}

    /**
     * Decodes the request body as JSON, returning `null` for an empty body.
     *
     * @throws \JsonException when the body is not valid JSON
     */
    public function json(): mixed
    {
        return $this->body === '' ? null : JsonHelper::decode($this->body);
    }
}
