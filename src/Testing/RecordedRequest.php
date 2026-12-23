<?php

declare(strict_types=1);

namespace Dapr\Testing;

use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Psr7\Query;
use Psr\Http\Message\StreamInterface;

/**
 * A request recorded by {@see FakeSidecar}.
 */
final readonly class RecordedRequest
{
    /**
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
     * @param array{
     *     body?: string|StreamInterface|null,
     *     query?: string|array<array-key, mixed>,
     *     headers?: array<array-key, mixed>,
     *     stream?: bool,
     *     unbounded?: bool,
     *     forwarded?: bool,
     * } $options transport options from {@see \Dapr\Client\Transport\SidecarTransport::request()}
     *
     * @internal
     */
    public static function fromOptions(string $method, string $path, array $options): self
    {
        $query = $options['query'] ?? [];
        $headers = [];
        /** @var array<array-key, string|array<array-key, string>> $sent */
        $sent = $options['headers'] ?? [];
        foreach ($sent as $name => $value) {
            $headers[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : $value;
        }

        return new self(
            strtoupper($method),
            $path,
            is_string($query) ? Query::parse($query) : $query,
            $headers,
            (string) ($options['body'] ?? ''),
        );
    }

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
