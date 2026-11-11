<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\Client\ReentrancyTokenContext;
use Dapr\Middleware\IRequestMiddleware;
use Dapr\Middleware\IResponseMiddleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Middleware that extracts and sets actor reentrancy tokens.
 *
 * Uses ReentrancyTokenContext for request-scoped token storage,
 * replacing the previous static mutable state.
 */
class ActorToken implements IRequestMiddleware, IResponseMiddleware
{
    public function __construct(
        public readonly ReentrancyTokenContext $tokenContext,
    ) {}

    #[\Override]
    public function request(RequestInterface $request): RequestInterface
    {
        if ($request->hasHeader('Dapr-Reentrancy-Id')) {
            $this->tokenContext->setToken($request->getHeader('Dapr-Reentrancy-Id'));
            return $request;
        }

        $this->tokenContext->clearToken();

        return $request;
    }

    #[\Override]
    public function response(ResponseInterface $response): ResponseInterface
    {
        if ($this->tokenContext->hasToken()) {
            return $response->withHeader('Dapr-Reentrancy-Id', $this->tokenContext->getToken());
        }

        return $response;
    }
}
