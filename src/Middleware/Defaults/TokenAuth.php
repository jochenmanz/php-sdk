<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\exceptions\Http\Unauthorized;
use Dapr\Middleware\IRequestMiddleware;
use Psr\Http\Message\RequestInterface;

/**
 * Class TokenAuth
 * @package Dapr\Middleware\Defaults
 */
class TokenAuth implements IRequestMiddleware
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
