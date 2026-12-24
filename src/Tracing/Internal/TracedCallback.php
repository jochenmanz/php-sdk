<?php

declare(strict_types=1);

namespace Dapr\Tracing\Internal;

use Closure;
use Dapr\AppCallback\Internal\RouteTable;
use Dapr\Workflow\Internal\Worker\HttpExecutor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Answers a callback as a part of the trace that arrives with it, and records it when the app uses OpenTelemetry.
 *
 * @internal
 */
final class TracedCallback
{
    /** From this HTTP status on, the app is to blame and not the request. */
    private const int FIRST_ERROR = 500;

    /** Health checks come every few seconds. Workflows are replayed again and again; their activities have spans of their own. */
    private const array NOT_RECORDED = ['/healthz', HttpExecutor::PATH];

    private function __construct() {}

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $answer
     */
    public static function serve(
        ServerRequestInterface $request,
        RouteTable $routes,
        Closure $answer,
    ): ResponseInterface {
        $trace = CurrentTrace::of(
            $request->getHeader('traceparent')[0] ?? null,
            $request->getHeader('tracestate')[0] ?? null,
        );
        if (in_array($request->getUri()->getPath(), self::NOT_RECORDED, true)) {
            return CurrentTrace::during($trace, static fn(): ResponseInterface => $answer($request));
        }

        return RecordedSpan::during(
            $trace,
            static fn(): array => self::describe($request, $routes),
            static function (?RecordedSpan $span) use ($request, $answer): ResponseInterface {
                $response = $answer($request);
                $span?->answered($response->getStatusCode(), self::FIRST_ERROR);

                return $response;
            },
        );
    }

    /**
     * @return array{non-empty-string, array<non-empty-string, string>}
     */
    private static function describe(ServerRequestInterface $request, RouteTable $routes): array
    {
        $method = $request->getMethod() ?: 'HTTP';
        $path = $request->getUri()->getPath();
        $attributes = ['http.request.method' => $method, 'url.path' => $path];
        $route = $routes->match($method, $path)?->route;

        return (
            $route === null ? [$method, $attributes] : ["{$method} {$route}", [...$attributes, 'http.route' => $route]]
        );
    }
}
