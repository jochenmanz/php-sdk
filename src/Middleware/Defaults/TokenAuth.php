<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Middleware\RequestMiddleware;
use Psr\Http\Message\RequestInterface;

/**
 * Class TokenAuth
 * @package Dapr\Middleware\Defaults
 */
class TokenAuth implements RequestMiddleware
{
    #[\Override]
    public function request(RequestInterface $request): RequestInterface
    {
        $token = getenv('APP_API_TOKEN');
        if ($token === false || $token === '') {
            return $request;
        }

        if (!$request->hasHeader('dapr-api-token')) {
            throw new Unauthorized();
        }

        if (!hash_equals($token, $request->getHeader('dapr-api-token')[0] ?? '')) {
            throw new Unauthorized();
        }

        return $request;
    }
}
