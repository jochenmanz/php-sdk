<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\Middleware\RequestMiddleware;
use Dapr\Middleware\ResponseMiddleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class Tracing implements RequestMiddleware, ResponseMiddleware
{
    public const string TRACE_PARENT_KEY = '_dapr_trace_parent';
    public const string TRACE_STATE_KEY = '_dapr_trace_state';

    #[\Override]
    public function request(RequestInterface $request): RequestInterface
    {
        if ($request instanceof ServerRequestInterface && $request->hasHeader('traceparent')) {
            /** @var list<string> $traceParents */
            $traceParents = $request->getHeader('traceparent');
            $request = $request->withAttribute(self::TRACE_PARENT_KEY, $traceParents[0]);

            /** @var list<string> $traceStates */
            $traceStates = $request->getHeader('tracestate');
            $traceState = $request->hasHeader('tracestate') ? $traceStates[0] : null;
            $request = $request->withAttribute(self::TRACE_STATE_KEY, $traceState);
        }

        return $request;
    }

    #[\Override]
    public function response(ResponseInterface $response): ResponseInterface
    {
        return $response;
    }
}
