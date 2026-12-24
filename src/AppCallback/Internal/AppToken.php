<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Helpers\Internal\Environment;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Accepts only requests with the token in `APP_API_TOKEN`, which the sidecar sends as `dapr-api-token`. Without the
 * variable, every request is accepted.
 *
 * @internal
 */
final class AppToken
{
    private function __construct() {}

    /**
     * @throws Unauthorized
     */
    public static function check(ServerRequestInterface $request): void
    {
        $token = Environment::get('APP_API_TOKEN');
        // Dapr sends no token with the health checks of the app.
        $isHealthCheck = $request->getMethod() === 'GET' && $request->getUri()->getPath() === '/healthz';
        if ($token === null || $token === '' || $isHealthCheck) {
            return;
        }
        if (!hash_equals($token, $request->getHeader('dapr-api-token')[0] ?? '')) {
            throw new Unauthorized();
        }
    }
}
