<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\Client\ReentrancyTokenContext;
use Dapr\Middleware\RequestMiddleware;
use Dapr\Middleware\ResponseMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ActorToken implements RequestMiddleware, ResponseMiddleware
{
    public function __construct(
        public readonly ReentrancyTokenContext $tokenContext,
    ) {}

    #[\Override]
    public function request(ServerRequestInterface $request): ServerRequestInterface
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
