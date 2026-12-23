<?php

declare(strict_types=1);

namespace Dapr\Client\Transport;

use Dapr\Exceptions\DaprThrowable;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

interface SidecarTransport
{
    /**
     * @param string $path percent-encoded API path (e.g., `/v1.0/state/statestore`)
     * @param array{
     *     body?: string|StreamInterface|null,
     *     query?: string|array<array-key, mixed>,
     *     headers?: array<array-key, mixed>,
     *     stream?: bool,
     *     unbounded?: bool,
     *     forwarded?: bool,
     * } $options `body`, `query` (query string or map), `headers`, `stream` (streaming response body), `unbounded`
     *            (disables total timeout for long-lived streams; normal streamed calls keep the timeout), and
     *            `forwarded` (returns 3xx responses from an invoked app instead of rejecting them)
     *
     * @return PromiseInterface<ResponseInterface> fulfilled with a 2xx response (or 3xx when `forwarded`); rejected
     *                                             with a {@see DaprThrowable}: {@see \Dapr\Exceptions\DaprException}
     *                                             on error statuses or {@see \Dapr\Exceptions\SidecarUnavailable} when
     *                                             no response arrived
     */
    public function request(string $method, string $path, array $options = []): PromiseInterface;
}
