<?php

declare(strict_types=1);

namespace Dapr\Middleware\Defaults;

use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Helpers\Internal\Environment;
use Dapr\Helpers\Internal\Secret;
use Dapr\Middleware\RequestMiddleware;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Validates the sidecar's `dapr-api-token` header on every callback against the configured token, or `APP_API_TOKEN`
 * from the environment. When no token is configured, all callbacks are accepted.
 *
 * `GET /healthz` is exempt because Dapr app health checks do not send a token.
 *
 * Reads `getenv()`, `$_SERVER`, and `$_ENV` so tokens populated by php-fpm (`clear_env = yes`) or a framework's
 * `.env` loader are still discovered.
 */
final class TokenAuth implements RequestMiddleware
{
    public function __construct(
        #[\SensitiveParameter]
        private readonly ?string $token = null,
    ) {}

    #[\Override]
    public function request(ServerRequestInterface $request): ServerRequestInterface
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

    private static function isHealthCheck(ServerRequestInterface $request): bool
    {
        return $request->getMethod() === 'GET' && $request->getUri()->getPath() === '/healthz';
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [...get_object_vars($this), 'token' => Secret::hide($this->token)];
    }
}
