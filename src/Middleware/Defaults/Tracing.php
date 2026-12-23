<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\Middleware\RequestMiddleware;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Keeps the W3C trace headers of a callback, which the app handler repeats on its response.
 */
final class Tracing implements RequestMiddleware
{
    public const string TRACE_PARENT_KEY = '_dapr_trace_parent';
    public const string TRACE_STATE_KEY = '_dapr_trace_state';

    #[\Override]
    public function request(ServerRequestInterface $request): ServerRequestInterface
    {
        if (!$request->hasHeader('traceparent')) {
            return $request;
        }

        return $request->withAttribute(
            self::TRACE_PARENT_KEY,
            $request->getHeader('traceparent')[0] ?? '',
        )->withAttribute(self::TRACE_STATE_KEY, $request->getHeader('tracestate')[0] ?? null);
    }
}
