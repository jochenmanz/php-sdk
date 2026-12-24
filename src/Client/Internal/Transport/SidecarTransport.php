<?php

declare(strict_types=1);

namespace Dapr\Client\Internal\Transport;

use Dapr\Exceptions\DaprThrowable;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * @phpstan-type RequestOptions array{
 *     body?: string|StreamInterface|null,
 *     query?: string|array<array-key, mixed>,
 *     headers?: array<array-key, mixed>,
 *     stream?: bool,
 *     forwarded?: bool,
 * }
 *
 * @internal
 */
interface SidecarTransport
{
    /**
     * @param string $path percent-encoded API path (e.g., `/v1.0/state/statestore`)
     * @param RequestOptions $options `body`, `query` (query string or map), `headers`, `stream` (streaming response
     *                                body), and `forwarded` (returns 3xx responses from an invoked app instead of
     *                                rejecting them)
     *
     * @return PromiseInterface<ResponseInterface> fulfilled with a 2xx response (or 3xx when `forwarded`); rejected
     *                                             with a {@see DaprThrowable}: {@see \Dapr\Exceptions\DaprException}
     *                                             on error statuses or {@see \Dapr\Exceptions\SidecarUnavailable} when
     *                                             no response arrived
     */
    public function request(string $method, string $path, array $options = []): PromiseInterface;
}
