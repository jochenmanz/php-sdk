<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Middleware\RequestMiddleware;
use Psr\Http\Message\RequestInterface;

/**
 * Checks the sidecar's `dapr-api-token` header on every callback against the app API token: the one passed here, or
 * else `APP_API_TOKEN` from the environment. Without a token every callback is accepted.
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
        $token = $this->token ?? self::environmentToken();
        if ($token === null || $token === '') {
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

    private static function environmentToken(): ?string
    {
        foreach ([
            getenv('APP_API_TOKEN'),
            $_SERVER['APP_API_TOKEN'] ?? null,
            $_ENV['APP_API_TOKEN'] ?? null,
        ] as $token) {
            if (is_string($token) && $token !== '') {
                return $token;
            }
        }

        return null;
    }
}
