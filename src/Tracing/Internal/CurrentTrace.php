<?php

declare(strict_types=1);

namespace Dapr\Tracing\Internal;

use Closure;
use Dapr\Concurrency\Internal\FiberLocal;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;

/**
 * The W3C trace context of the work in progress, which the calls to the sidecar carry on. Without it, a trace would end at
 * this app.
 *
 * It comes from the active span of OpenTelemetry, or else from the callback or activity that runs in this fiber, or from the
 * request that PHP serves.
 *
 * @phpstan-import-type RequestOptions from \Dapr\Client\Transport\SidecarTransport
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small method per source of the trace
final class CurrentTrace
{
    /** @var FiberLocal<array<string, string>>|null */
    private static ?FiberLocal $ofWork = null;

    /** Pieces of work that run outside any fiber */
    private static int $outsideFibers = 0;

    private function __construct() {}

    /**
     * Runs a piece of work whose calls belong to a trace.
     *
     * @template T
     *
     * @param ?string $parent the `traceparent` that arrived with the work; null when it has no trace
     * @param Closure(): T $work
     *
     * @return T
     */
    public static function during(?string $parent, ?string $state, Closure $work): mixed
    {
        $trace = self::ofWork();
        $outer = $trace->get();
        $trace->set(self::wellFormed($parent, $state));
        $isOutsideFibers = \Fiber::getCurrent() === null;
        self::$outsideFibers += $isOutsideFibers ? 1 : 0;
        try {
            return $work();
        } finally {
            self::$outsideFibers -= $isOutsideFibers ? 1 : 0;
            // Coroutines of Swoole share one value and end in any order, so the last one must leave nothing behind.
            $trace->set($isOutsideFibers && self::$outsideFibers === 0 ? [] : $outer);
        }
    }

    /**
     * Adds the trace to the headers of a request, unless the caller has set one.
     *
     * @param RequestOptions $options
     *
     * @return RequestOptions
     */
    public static function onto(array $options): array
    {
        $trace = self::headers();
        if ($trace === []) {
            return $options;
        }
        $headers = $options['headers'] ?? [];
        if (array_any(
            $headers,
            static fn(mixed $_, int|string $name): bool => strcasecmp((string) $name, 'traceparent') === 0,
        )) {
            return $options;
        }

        return ['headers' => $trace + $headers] + $options;
    }

    /**
     * The headers `traceparent` and `tracestate`, or none.
     *
     * @return array<string, string>
     */
    public static function headers(): array
    {
        return self::ofOpenTelemetry() ?: self::ofWork()->get() ?: self::ofServedRequest();
    }

    /**
     * An app with OpenTelemetry records its own spans, so the calls belong below the one that is active.
     *
     * @return array<string, string>
     */
    private static function ofOpenTelemetry(): array
    {
        if (!class_exists(TraceContextPropagator::class)) {
            return [];
        }
        $headers = [];
        // In the fiber of a task, OpenTelemetry warns that it uses the context of the main program, which is what we want.
        set_error_handler(static fn(): bool => true, E_USER_WARNING);
        try {
            TraceContextPropagator::getInstance()->inject($headers);
        } finally {
            restore_error_handler();
        }

        /** @var array<string, string> */
        return $headers;
    }

    /**
     * Controllers of a framework are not called through the app handler. A long-running server has no such variables.
     *
     * @return array<string, string>
     */
    private static function ofServedRequest(): array
    {
        [$parent, $state] = [$_SERVER['HTTP_TRACEPARENT'] ?? null, $_SERVER['HTTP_TRACESTATE'] ?? null];

        return self::wellFormed(is_string($parent) ? $parent : null, is_string($state) ? $state : null);
    }

    /**
     * What anybody has sent goes into a request only if it is well-formed.
     *
     * @return array<string, string>
     */
    private static function wellFormed(?string $parent, ?string $state): array
    {
        if ($parent === null || preg_match('/^[0-9a-f]{2}-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$/D', $parent) !== 1) {
            return [];
        }

        return (
            $state !== null && preg_match('/^[\x20-\x7e]{1,512}$/D', $state) === 1
                ? ['traceparent' => $parent, 'tracestate' => $state]
                : ['traceparent' => $parent]
        );
    }

    /**
     * @return FiberLocal<array<string, string>>
     */
    private static function ofWork(): FiberLocal
    {
        /** @var array<string, string> $none */
        $none = [];

        return self::$ofWork ??= new FiberLocal($none);
    }
}
