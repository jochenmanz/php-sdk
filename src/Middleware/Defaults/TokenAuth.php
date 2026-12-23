<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Helpers\Internal\Environment;
use Dapr\Middleware\RequestMiddleware;
use Psr\Http\Message\RequestInterface;

/**
 * Checks the sidecar's `dapr-api-token` header on every callback against the app API token: the one passed here, or
 * else `APP_API_TOKEN` from the environment. Without a token every callback is accepted.
 *
 * `GET /healthz` is accepted without a token, because the sidecar's app health checks do not send one.
 *
 * The environment is read through `getenv()`, `$_SERVER` and `$_ENV`, so a token that php-fpm (`clear_env = yes`) or a
 * framework's `.env` loader only puts into one of them still counts.
 */
class TokenAuth implements RequestMiddleware
{
    public function __construct(
        #[\SensitiveParameter]
        private readonly ?string $token = null,
    ) {}

    #[\Override]
    public function request(RequestInterface $request): RequestInterface
    {
        $token = $this->token ?? Environment::get('APP_API_TOKEN');
        if ($token === null || $token === '' || self::isHealthCheck($request)) {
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

    private static function isHealthCheck(RequestInterface $request): bool
    {
        return $request->getMethod() === 'GET' && $request->getUri()->getPath() === '/healthz';
    }
}
