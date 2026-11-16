<?php

declare(strict_types=1);

namespace Dapr\Client\Transport;

use Dapr\Exceptions\DaprThrowable;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * How the client handlers reach the sidecar's HTTP API. Handlers describe each call in Dapr's terms (method, path,
 * query, headers, body) and never touch an HTTP library; {@see GuzzleTransport} is the default implementation.
 *
 * Implement it to route calls elsewhere, for example a fake sidecar in tests:
 *
 *     $client = DaprClient::create(transport: new class implements SidecarTransport { ... });
 */
interface SidecarTransport
{
    /**
     * Sends one call to the sidecar.
     *
     * @param string $path the API path, such as `/v1.0/state/statestore`, already percent-encoded
     * @param array{
     *     body?: string|StreamInterface|null,
     *     query?: string|array<array-key, mixed>,
     *     headers?: array<array-key, mixed>,
     *     stream?: bool,
     *     unbounded?: bool,
     * } $options `body`, `query` (a query string or name => value pairs), `headers`, and `stream`, which asks for a
     *            response body that is read as it arrives, and `unbounded`, which lifts the
     *            call's time limit for a subscription that stays open (a streamed call otherwise keeps its limit)
     *
     * @return PromiseInterface<ResponseInterface> fulfilled with a 2xx or 3xx response; rejected with a
     *                                             {@see DaprThrowable}: {@see \Dapr\Exceptions\DaprException} for an
     *                                             error status, {@see \Dapr\Exceptions\SidecarUnavailable} when no
     *                                             response arrived
     */
    public function request(string $method, string $path, array $options = []): PromiseInterface;
}
