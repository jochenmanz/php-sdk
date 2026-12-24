<?php

declare(strict_types=1);

namespace Dapr\Tracing\Internal;

use Dapr\Client\Internal\Transport\SidecarTransport;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Sends requests to the sidecar as a part of the current trace, and records each one when the app uses OpenTelemetry.
 *
 * @phpstan-import-type RequestOptions from SidecarTransport
 *
 * @internal
 */
final class TracedCall
{
    private const int FIRST_ERROR = 400;

    private function __construct() {}

    /**
     * @param RequestOptions $options see {@see SidecarTransport::request()}; a trace among its headers wins
     *
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    public static function send(
        SidecarTransport $transport,
        string $method,
        string $path,
        array $options = [],
    ): PromiseInterface {
        if (self::hasTrace($options['headers'] ?? [])) {
            return $transport->request($method, $path, $options);
        }
        $trace = CurrentTrace::headers();
        $span = RecordedSpan::ofCall($trace, static fn(): array => self::describe($method, $path));
        $trace = $span?->headers() ?? $trace;
        if ($trace !== []) {
            $options = ['headers' => $trace + ($options['headers'] ?? [])] + $options;
        }
        if ($span === null) {
            return $transport->request($method, $path, $options);
        }

        return self::recorded($span, static fn(): PromiseInterface => $transport->request($method, $path, $options));
    }

    /**
     * @param \Closure(): PromiseInterface<ResponseInterface, mixed> $send
     *
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    private static function recorded(RecordedSpan $span, \Closure $send): PromiseInterface
    {
        try {
            $request = $send();
        } catch (Throwable $unsent) {
            $span->fail($unsent);
            $span->end();
            throw $unsent;
        }
        $request->then(static function (ResponseInterface $response) use ($span): void {
            $span->answered($response->getStatusCode(), self::FIRST_ERROR);
            $span->end();
        }, static function (Throwable $failure) use ($span): void {
            $span->fail($failure);
            $span->end();
        });
        if ($request->getState() !== PromiseInterface::PENDING) {
            Utils::queue()->run(); // the call is over, and nobody may wait for the next one
        }

        return $request;
    }

    /**
     * The name has no keys or IDs in it, so that all calls of one kind can be compared.
     *
     * @return array{non-empty-string, array<non-empty-string, string>}
     */
    private static function describe(string $method, string $path): array
    {
        // "/v1.0/state/statestore/order-7" becomes "GET state/statestore"
        $parts = array_slice(explode('/', $path), 2);
        $target = in_array($parts[0] ?? '', ['jobs', 'metadata'], true)
            ? $parts[0]
            : implode('/', array_slice($parts, 0, 2));

        return ["{$method} {$target}", ['http.request.method' => $method, 'url.path' => $path]];
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    private static function hasTrace(array $headers): bool
    {
        return array_any(
            $headers,
            static fn(mixed $_, int|string $name): bool => strcasecmp((string) $name, 'traceparent') === 0,
        );
    }
}
