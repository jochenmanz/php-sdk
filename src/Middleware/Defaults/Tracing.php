<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\Middleware\IRequestMiddleware;
use Dapr\Middleware\IResponseMiddleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class Tracing implements IRequestMiddleware, IResponseMiddleware
{
    public const string TRACE_PARENT_KEY = '_dapr_trace_parent';
    public const string TRACE_STATE_KEY = '_dapr_trace_state';

    #[\Override]
    public function request(RequestInterface $request): RequestInterface
    {
        if ($request->hasHeader('traceparent')) {
            $request = $request->withAttribute(self::TRACE_PARENT_KEY, $request->getHeader('traceparent')[0]);
            $traceState = $request->hasHeader('tracestate') ? $request->getHeader('tracestate')[0] : null;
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
