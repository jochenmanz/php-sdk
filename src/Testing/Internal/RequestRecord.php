<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\Query;
use Psr\Http\Message\StreamInterface;

/**
 * Turns the arguments of a transport call into what a test reads.
 *
 * @internal
 */
final class RequestRecord
{
    private function __construct() {}

    /**
     * @param array{
     *     body?: string|StreamInterface|null,
     *     query?: string|array<array-key, mixed>,
     *     headers?: array<array-key, mixed>,
     *     stream?: bool,
     *     forwarded?: bool,
     * } $options transport options from {@see \Dapr\Client\Internal\Transport\SidecarTransport::request()}
     */
    public static function of(string $method, string $path, array $options): RecordedRequest
    {
        $query = $options['query'] ?? [];
        $headers = [];
        /** @var array<array-key, string|array<array-key, string>> $sent */
        $sent = $options['headers'] ?? [];
        foreach ($sent as $name => $value) {
            $headers[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : $value;
        }

        return new RecordedRequest(
            strtoupper($method),
            $path,
            is_string($query) ? Query::parse($query) : $query,
            $headers,
            (string) ($options['body'] ?? ''),
        );
    }
}
